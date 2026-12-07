<?php

namespace App\Http\Requests;

use Illuminate\Http\Exceptions\HttpResponseException;

class RespondLaborRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isHr() ?? false;
    }

    protected function prepareForValidation(): void
    {
        // No aprobar sin el adjunto/comentario si el navegador pierde el multipart.
        if (str_starts_with(strtolower($this->header('Content-Type', '')), 'multipart/form-data')
            && $this->request->count() === 0 && $this->files->count() === 0) {
            throw new HttpResponseException(response()->json([
                'success' => false,
                'message' => 'La respuesta llegó vacía. No se guardó ningún cambio. Vuelve a seleccionar el adjunto e inténtalo nuevamente.',
            ], 400));
        }
    }

    public function rules(): array
    {
        return [
            'observation' => [$this->is('api/hr/requests/*/reject') ? 'required' : 'nullable', 'string', 'max:2000'],
            // La intención viaja en la URL para detectar también un archivo perdido.
            'response_document' => [$this->query('with_document') === '1' ? 'required' : 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp,heic,heif', 'max:10240'],
        ];
    }

    public function messages(): array
    {
        return [
            'response_document.required' => 'El adjunto de RRHH no llegó. Vuelve a seleccionarlo antes de responder.',
            'response_document.uploaded' => 'No se pudo cargar el adjunto de RRHH. Vuelve a seleccionarlo.',
            'response_document.file' => 'Selecciona un archivo válido para la respuesta.',
            'response_document.mimes' => 'El adjunto debe ser PDF, JPG, PNG, WEBP, HEIC o HEIF.',
            'response_document.max' => 'El adjunto de RRHH no debe superar los 10 MB.',
        ];
    }
}
