<?php

namespace App\Services;

use App\Enums\RequestStatus;
use App\Models\LaborRequest;
use App\Models\RequestCategory;
use App\Models\RequestHistory;
use App\Models\Role;
use App\Models\User;
use App\Models\Worker;
use App\Notifications\LaborRequestNotification;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class LaborRequestService
{
    public function __construct(private readonly AreaAvailabilityService $availability) {}
    public function create(Worker $worker, array $data, array $files, User $actor): LaborRequest
    {
        $category = RequestCategory::query()->whereKey($data['category_id'])->where('active', true)->first();
        if (! $category) {
            throw ValidationException::withMessages(['category_id' => ['La categoría no existe o está inactiva.']]);
        }
        $start = Carbon::parse($data['start_date'])->startOfDay();
        if ($category->is_vacation && ! $worker->can_request_vacation) {
            throw ValidationException::withMessages(['category_id' => ['RRHH no ha habilitado las solicitudes de vacaciones para este trabajador.']]);
        }
        if (! $category->unrestricted_dates && $category->is_absence) {
            $maximumPastDays = $category->maximum_past_days ?? 0;
            if ($start->lt(today()->subDays($maximumPastDays))) {
                throw ValidationException::withMessages(['start_date' => ["La justificación puede registrarse hasta {$maximumPastDays} día(s) después de la falta."]]);
            }
        } elseif (! $category->unrestricted_dates && ! $category->is_absence && $start->lt(today()->addDays($category->minimum_notice_days))) {
            throw ValidationException::withMessages(['start_date' => ["La categoría exige {$category->minimum_notice_days} día(s) de anticipación."]]);
        }
        if ($category->requires_document && count($files) === 0) {
            throw ValidationException::withMessages(['documents' => ['Esta categoría requiere al menos un documento.']]);
        }
        return DB::transaction(function () use ($worker, $data, $files, $actor, $category) {
            if (! $category->is_absence) {
                $this->availability->assertAvailable($worker, $data['start_date'], $data['end_date']);
            }
            $request = LaborRequest::create(['worker_id' => $worker->id, 'category_id' => $category->id, 'start_date' => $data['start_date'], 'end_date' => $data['end_date'], 'reason' => $data['reason'], 'status' => RequestStatus::PENDING, 'requested_at' => now()]);
            foreach ($files as $file) {
                $this->storeDocument($request, $file);
                $this->history($request, $actor, 'DOCUMENTO_AGREGADO', 'Documento adjuntado: '.$file->getClientOriginalName());
            }
            $this->history($request, $actor, 'CREADA', 'Solicitud creada por el trabajador.');
            $worker->user->notify(new LaborRequestNotification('SOLICITUD_CREADA', $request->id, 'Su solicitud fue registrada y está pendiente de revisión.'));
            $this->notifyHr('NUEVA_SOLICITUD', $request, "Nueva solicitud #{$request->id} recibida.");

            return $request;
        });
    }

    public function cancel(LaborRequest $request, User $actor, ?string $comment = null): void
    {
        $allowed = $request->status === RequestStatus::PENDING || ($request->status === RequestStatus::APPROVED && $request->category->allow_approved_cancellation);
        if (! $allowed) {
            throw ValidationException::withMessages(['status' => ['La solicitud no puede cancelarse en su estado actual.']]);
        }
        DB::transaction(function () use ($request, $actor, $comment) {
            $request->update(['status' => RequestStatus::CANCELLED]);
            $this->history($request, $actor, 'CANCELADA', $comment);
            $request->worker->user->notify(new LaborRequestNotification('SOLICITUD_CANCELADA', $request->id, 'Su solicitud fue cancelada.'));
            $this->notifyHr('SOLICITUD_CANCELADA', $request, "La solicitud #{$request->id} fue cancelada.");
        });
    }

    public function respond(LaborRequest $request, User $actor, bool $approved, string $observation, ?UploadedFile $responseDocument = null): void
    {
        if ($request->status !== RequestStatus::PENDING) {
            throw ValidationException::withMessages(['status' => ['Solo se pueden responder solicitudes pendientes.']]);
        }
        $isAbsence = $request->category->is_absence;
        $storedPath = null;
        try {
            DB::transaction(function () use ($request, $actor, $approved, $observation, $isAbsence, $responseDocument, &$storedPath) {
                // El área se bloquea antes de leer ocupación y antes de aprobar.
                if ($approved && ! $isAbsence) {
                    $this->availability->assertAvailable($request->worker, $request->start_date->toDateString(), $request->end_date->toDateString());
                }
                $request = LaborRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
                if ($request->status !== RequestStatus::PENDING) {
                    throw ValidationException::withMessages(['status' => ['Solo se pueden responder solicitudes pendientes.']]);
                }
                if ($responseDocument) {
                    try {
                        $storedPath = $responseDocument->store("request-documents/{$request->id}/responses", config('filesystems.default'));
                    } catch (Throwable $storageError) {
                        report($storageError);
                        throw ValidationException::withMessages(['response_document' => ['No se pudo guardar el adjunto. La solicitud sigue pendiente; inténtalo nuevamente.']]);
                    }
                    if (! $storedPath) {
                        throw ValidationException::withMessages(['response_document' => ['No se pudo guardar el adjunto. La solicitud sigue pendiente; inténtalo nuevamente.']]);
                    }
                    $request->documents()->create([
                        'source' => 'HR', 'path' => $storedPath, 'stored_name' => basename($storedPath),
                        'original_name' => $responseDocument->getClientOriginalName(),
                        'mime_type' => $responseDocument->getMimeType() ?? 'application/octet-stream',
                        'size' => $responseDocument->getSize(),
                    ]);
                    $this->history($request, $actor, 'DOCUMENTO_AGREGADO', 'Adjunto de RRHH: '.$responseDocument->getClientOriginalName());
                }
                $status = $approved ? RequestStatus::APPROVED : RequestStatus::REJECTED;
                $request->update(['status' => $status, 'responded_at' => now(), 'hr_observation' => $observation]);
                $action = $approved ? 'APROBADA' : 'RECHAZADA';
                $this->history($request, $actor, $action, $observation);
                $request->worker->user->notify(new LaborRequestNotification("SOLICITUD_{$action}", $request->id, "Su solicitud fue {$status->value}."));
            });
        } catch (Throwable $error) {
            // El filesystem no participa en el rollback de la base de datos.
            if ($storedPath) {
                try {
                    Storage::disk(config('filesystems.default'))->delete($storedPath);
                } catch (Throwable $cleanupError) {
                    report($cleanupError);
                }
            }
            throw $error;
        }
    }

    private function storeDocument(LaborRequest $request, UploadedFile $file): void
    {
        $path = $file->store("request-documents/{$request->id}", config('filesystems.default'));
        $request->documents()->create(['original_name' => $file->getClientOriginalName(), 'stored_name' => basename($path), 'path' => $path, 'mime_type' => $file->getMimeType() ?? 'application/octet-stream', 'size' => $file->getSize()]);
    }

    private function history(LaborRequest $request, User $user, string $action, ?string $comment): void
    {
        RequestHistory::create(['labor_request_id' => $request->id, 'user_id' => $user->id, 'action' => $action, 'comment' => $comment]);
    }

    private function notifyHr(string $event, LaborRequest $request, string $message): void
    {
        User::whereHas('role', fn ($q) => $q->where('code', Role::HR))->get()->each->notify(new LaborRequestNotification($event, $request->id, $message));
    }
}
