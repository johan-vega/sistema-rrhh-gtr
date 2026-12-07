<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Models\Area;
use App\Models\LaborRequest;
use App\Models\RequestDocument;
use App\Models\Position;
use App\Models\RequestCategory;
use App\Models\Role;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LaborRequestApiTest extends TestCase
{
    use RefreshDatabase;

    private function roles(): array
    {
        return [Role::firstOrCreate(['code' => Role::HR], ['name' => 'RRHH']), Role::firstOrCreate(['code' => Role::WORKER], ['name' => 'Trabajador'])];
    }

    private function worker(string $email = 'worker@test.com'): User
    {
        [, $workerRole] = $this->roles();
        $area = Area::firstOrCreate(['name' => 'TI']);
        $position = Position::firstOrCreate(['name' => 'Analista']);
        $user = User::factory()->create(['email' => $email, 'role_id' => $workerRole->id]);
        Worker::create(['user_id' => $user->id, 'dni' => fake()->unique()->numerify('########'), 'first_name' => 'Ana', 'last_name' => 'Pérez', 'area_id' => $area->id, 'position_id' => $position->id]);

        return $user->fresh('worker');
    }

    private function category(array $overrides = []): RequestCategory
    {
        return RequestCategory::create(array_merge(['name' => fake()->unique()->word(), 'requires_document' => false, 'minimum_notice_days' => 0, 'active' => true], $overrides));
    }

    private function payload(RequestCategory $category, array $extra = []): array
    {
        return array_merge(['category_id' => $category->id, 'start_date' => today()->addDays(3)->toDateString(), 'end_date' => today()->addDays(4)->toDateString(), 'reason' => 'Motivo de prueba'], $extra);
    }

    public function test_hr_response_attachment_is_private_and_available_on_approval_and_rejection(): void
    {
        config(['filesystems.default' => 's3']);
        Storage::fake('s3');
        foreach (['approve' => 'APROBADA', 'reject' => 'RECHAZADA'] as $action => $status) {
            $owner = $this->worker("$action@test.com");
            Sanctum::actingAs($owner);
            $id = $this->post('/api/requests', $this->payload($this->category(), [
                'documents' => array_map(fn ($number) => UploadedFile::fake()->create("sustento-$number.pdf", 10, 'application/pdf'), range(1, 3)),
                'source' => 'HR',
            ]), ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.documents.0.source', 'WORKER')->json('data.id');
            [$hr] = $this->roles();
            $admin = User::factory()->create(['role_id' => $hr->id]);
            Sanctum::actingAs($admin);
            $data = $this->post("/api/hr/requests/$id/$action?with_document=1", [
                'observation' => 'Detalle de la respuesta',
                'response_document' => UploadedFile::fake()->create('Respuesta RRHH.pdf', 10, 'application/pdf'),
            ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.status', $status)
                ->assertJsonPath('data.hr_observation', 'Detalle de la respuesta')->assertJsonCount(4, 'data.documents')->json('data');
            $document = collect($data['documents'])->firstWhere('source', 'HR');
            $this->assertNotNull($document);
            $this->assertArrayNotHasKey('path', $document);
            $this->assertStringNotContainsString('r2', $document['download_url']);
            $this->get("/api/hr/requests/$id/documents/{$document['id']}")->assertOk()->assertDownload('Respuesta RRHH.pdf');
            $this->post("/api/hr/requests/$id/$action?with_document=1", [
                'observation' => 'Otro intento', 'response_document' => UploadedFile::fake()->create('duplicado.pdf', 10, 'application/pdf'),
            ], ['Accept' => 'application/json'])->assertUnprocessable();
            $this->assertSame(1, RequestDocument::where('labor_request_id', $id)->where('source', 'HR')->count());
            Sanctum::actingAs($owner);
            $this->getJson("/api/requests/$id")->assertOk()->assertJsonCount(4, 'data.documents');
            $this->get("/api/requests/$id/documents/{$document['id']}")->assertOk()->assertDownload('Respuesta RRHH.pdf');
            Sanctum::actingAs($this->worker("other-$action@test.com"));
            $this->getJson("/api/requests/$id/documents/{$document['id']}")->assertForbidden();
            $this->postJson("/api/hr/requests/$id/$action", ['observation' => 'No autorizado'])->assertForbidden();
            Sanctum::actingAs($admin);
            $paths = LaborRequest::findOrFail($id)->documents->pluck('path')->all();
            $this->deleteJson("/api/hr/requests/$id")->assertOk();
            foreach ($paths as $path) Storage::disk('s3')->assertMissing($path);
        }
    }

    public function test_hr_response_attachment_is_optional_and_accepts_ten_mb(): void
    {
        config(['filesystems.default' => 's3']);
        Storage::fake('s3');
        $owner = $this->worker();
        [$hr] = $this->roles();
        $admin = User::factory()->create(['role_id' => $hr->id]);
        foreach (['approve', 'reject'] as $action) {
            foreach ([false, true] as $withFile) {
                Sanctum::actingAs($owner);
                $id = $this->postJson('/api/requests', $this->payload($this->category()))->assertCreated()->json('data.id');
                Sanctum::actingAs($admin);
                if ($withFile) {
                    $this->post("/api/hr/requests/$id/$action?with_document=1", [
                        'observation' => 'Respuesta', 'response_document' => UploadedFile::fake()->create('respuesta.pdf', 10240, 'application/pdf'),
                    ], ['Accept' => 'application/json'])->assertOk()->assertJsonCount(1, 'data.documents')->assertJsonPath('data.documents.0.source', 'HR');
                } else {
                    $this->postJson("/api/hr/requests/$id/$action", ['observation' => 'Respuesta'])->assertOk()->assertJsonCount(0, 'data.documents');
                }
            }
        }
    }

    public function test_invalid_or_missing_hr_attachment_does_not_change_request_status(): void
    {
        config(['filesystems.default' => 's3']);
        Storage::fake('s3');
        Sanctum::actingAs($this->worker());
        $id = $this->postJson('/api/requests', $this->payload($this->category()))->assertCreated()->json('data.id');
        [$hr] = $this->roles();
        Sanctum::actingAs(User::factory()->create(['role_id' => $hr->id]));
        foreach (['approve', 'reject'] as $action) {
            foreach ([null, UploadedFile::fake()->create('grande.pdf', 10241, 'application/pdf'),
                UploadedFile::fake()->createWithContent('script.exe', '<?php echo "no";'),
                [UploadedFile::fake()->create('uno.pdf', 10, 'application/pdf')]] as $file) {
                $this->post("/api/hr/requests/$id/$action?with_document=1", [
                    'observation' => 'Respuesta de prueba', 'response_document' => $file,
                ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('response_document');
            }
        }
        $this->post("/api/hr/requests/$id/reject?with_document=1", [
            'response_document' => UploadedFile::fake()->create('respuesta.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('observation');
        $this->post("/api/hr/requests/$id/approve?with_document=1", [], ['Content-Type' => 'multipart/form-data; boundary=test', 'Accept' => 'application/json'])->assertStatus(400);
        $this->assertDatabaseHas('labor_requests', ['id' => $id, 'status' => 'PENDIENTE']);
        $this->assertDatabaseCount('request_documents', 0);
        $this->assertCount(0, Storage::disk('s3')->allFiles());
    }

    public function test_hr_storage_failure_leaves_request_pending(): void
    {
        config(['filesystems.default' => 's3']);
        Sanctum::actingAs($this->worker());
        $id = $this->postJson('/api/requests', $this->payload($this->category()))->assertCreated()->json('data.id');
        [$hr] = $this->roles();
        Sanctum::actingAs(User::factory()->create(['role_id' => $hr->id]));
        $disk = \Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->once()->andReturn(false);
        Storage::shouldReceive('disk')->with('s3')->once()->andReturn($disk);
        $this->post("/api/hr/requests/$id/approve?with_document=1", [
            'response_document' => UploadedFile::fake()->create('respuesta.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('response_document');
        $this->assertDatabaseHas('labor_requests', ['id' => $id, 'status' => 'PENDIENTE']);
        $this->assertDatabaseCount('request_documents', 0);
    }

    public function test_hr_attachment_is_removed_if_transaction_fails_after_storage(): void
    {
        config(['filesystems.default' => 's3']);
        Storage::fake('s3');
        Sanctum::actingAs($this->worker());
        $id = $this->postJson('/api/requests', $this->payload($this->category()))->assertCreated()->json('data.id');
        [$hr] = $this->roles();
        $admin = User::factory()->create(['role_id' => $hr->id]);
        $dispatcher = RequestDocument::getEventDispatcher();
        RequestDocument::setEventDispatcher(clone $dispatcher);
        RequestDocument::created(fn () => throw new \RuntimeException('Simular fallo después de guardar'));
        try {
            app(\App\Services\LaborRequestService::class)->respond(LaborRequest::findOrFail($id), $admin, true, '', UploadedFile::fake()->create('respuesta.pdf', 10, 'application/pdf'));
            $this->fail('Debió fallar la transacción');
        } catch (\RuntimeException $error) {
            $this->assertSame('Simular fallo después de guardar', $error->getMessage());
        } finally {
            RequestDocument::setEventDispatcher($dispatcher);
        }
        $this->assertDatabaseHas('labor_requests', ['id' => $id, 'status' => 'PENDIENTE']);
        $this->assertDatabaseCount('request_documents', 0);
        $this->assertCount(0, Storage::disk('s3')->allFiles());
    }

    public function test_three_documents_preserve_names_and_private_access_for_worker_and_hr(): void
    {
        config(['filesystems.default' => 's3']);
        Storage::fake('s3');
        $owner = $this->worker();
        Sanctum::actingAs($owner);
        $files = array_map(fn ($name) => UploadedFile::fake()->create($name, 10, 'application/pdf'), ['uno.pdf', 'dos.pdf', 'tres.pdf']);
        $data = $this->post('/api/requests', $this->payload($this->category(['requires_document' => true]), ['documents' => $files]), ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonCount(3, 'data.documents')->json('data');
        $id = $data['id'];
        foreach ($data['documents'] as $i => $document) {
            $this->assertSame($files[$i]->getClientOriginalName(), $document['original_name']);
            $this->get("/api/requests/$id/documents/{$document['id']}")->assertOk()->assertDownload($document['original_name']);
        }
        $this->assertCount(3, Storage::disk('s3')->allFiles());
        Sanctum::actingAs($this->worker('other@test.com'));
        foreach ($data['documents'] as $document) {
            $this->getJson("/api/requests/$id/documents/{$document['id']}")->assertForbidden();
        }
        [$hr] = $this->roles();
        Sanctum::actingAs(User::factory()->create(['role_id' => $hr->id]));
        $this->getJson("/api/hr/requests/$id")->assertOk()->assertJsonCount(3, 'data.documents');
        foreach ($data['documents'] as $document) {
            $this->get("/api/hr/requests/$id/documents/{$document['id']}")->assertOk()->assertDownload($document['original_name']);
        }
    }

    public function test_document_batch_rejects_four_files_or_any_file_over_ten_mb_without_persisting(): void
    {
        Storage::fake(config('filesystems.default'));
        Sanctum::actingAs($this->worker());
        $category = $this->category(['requires_document' => true]);
        $four = array_map(fn ($i) => UploadedFile::fake()->create("$i.pdf", 10, 'application/pdf'), range(1, 4));
        $this->post('/api/requests', $this->payload($category, ['documents' => $four]), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('documents');
        $this->post('/api/requests', $this->payload($category, ['documents' => [
            UploadedFile::fake()->create('ok.pdf', 10, 'application/pdf'),
            UploadedFile::fake()->create('grande.pdf', 10241, 'application/pdf'),
        ]]), ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('documents.1');
        $this->assertDatabaseCount('labor_requests', 0);
        $this->assertDatabaseCount('request_documents', 0);
        $this->assertCount(0, Storage::disk(config('filesystems.default'))->allFiles());
    }

    public function test_vacation_permission_blocks_new_requests_but_preserves_other_categories_and_existing_requests(): void
    {
        $user = $this->worker();
        Sanctum::actingAs($user);
        $vacation = $this->category(['name' => 'Vacaciones', 'is_vacation' => true]);
        $id = $this->postJson('/api/requests', $this->payload($vacation))->assertCreated()->json('data.id');
        $user->worker->update(['can_request_vacation' => false]);
        // El indicador sigue funcionando aunque RRHH cambie el nombre de la categoría.
        $vacation->update(['name' => 'Descanso vacacional']);
        $this->getJson("/api/categories/{$vacation->id}")->assertOk()->assertJsonPath('data.can_submit', false)->assertJsonPath('data.is_vacation', true);
        $this->postJson('/api/requests', $this->payload($vacation, ['can_request_vacation' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors('category_id');
        $this->postJson('/api/requests', $this->payload($this->category()))->assertCreated();
        $this->getJson("/api/requests/$id")->assertOk();
        [$hr] = $this->roles();
        Sanctum::actingAs(User::factory()->create(['role_id' => $hr->id]));
        $this->postJson("/api/hr/requests/$id/approve", ['observation' => 'Aprobada antes de restringir futuras solicitudes'])
            ->assertOk()->assertJsonPath('data.status', 'APROBADA');
        $user->worker->update(['can_request_vacation' => true]);
        Sanctum::actingAs($user->fresh('worker'));
        $this->getJson("/api/categories/{$vacation->id}")->assertOk()->assertJsonPath('data.can_submit', true);
        $this->postJson('/api/requests', $this->payload($vacation))->assertCreated();
    }

    public function test_login_returns_sanctum_token(): void
    {
        [$hr] = $this->roles();
        User::factory()->create(['email' => 'hr@test.com', 'password' => 'password', 'role_id' => $hr->id]);
        $response = $this->postJson('/api/login', ['email' => 'hr@test.com', 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['token', 'user']]);

        $this->getJson('/api/me', ['Authorization' => 'Bearer '.$response->json('data.token')])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_health_endpoint_is_public_and_only_returns_safe_runtime_configuration(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'API funcionando')
            ->assertJsonStructure(['upload_limits' => ['file', 'request']]);
    }

    public function test_worker_can_create_request_without_required_document(): void
    {
        $user = $this->worker();
        $category = $this->category();
        Sanctum::actingAs($user);
        $this->postJson('/api/requests', $this->payload($category))->assertCreated()->assertJsonPath('data.status', 'PENDIENTE');
        $this->assertDatabaseHas('labor_requests', ['worker_id' => $user->worker->id, 'status' => 'PENDIENTE']);
    }

    public function test_hr_can_enable_and_disable_unrestricted_dates_without_losing_previous_limits(): void
    {
        [$hr] = $this->roles();
        Sanctum::actingAs(User::factory()->create(['role_id' => $hr->id]));
        $data = ['name' => 'Permiso configurable', 'requires_document' => false, 'minimum_notice_days' => 15, 'maximum_past_days' => 7];
        $id = $this->postJson('/api/hr/categories', $data)->assertCreated()->assertJsonPath('data.unrestricted_dates', false)->json('data.id');
        $this->putJson("/api/hr/categories/$id", [...$data, 'unrestricted_dates' => true])->assertOk()
            ->assertJsonPath('data.unrestricted_dates', true)->assertJsonPath('data.minimum_notice_days', 15)->assertJsonPath('data.maximum_past_days', 7);
        $this->getJson("/api/categories/$id")->assertOk()->assertJsonPath('data.unrestricted_dates', true);
        $this->getJson('/api/hr/categories')->assertOk()->assertJsonPath('data.0.unrestricted_dates', true);
        $this->putJson("/api/hr/categories/$id", $data)->assertOk()->assertJsonPath('data.unrestricted_dates', true);
        $this->putJson("/api/hr/categories/$id", [...$data, 'unrestricted_dates' => false])->assertOk()->assertJsonPath('data.unrestricted_dates', false);
        $this->postJson('/api/hr/categories', [...$data, 'name' => 'Libre desde creación', 'unrestricted_dates' => true])
            ->assertCreated()->assertJsonPath('data.unrestricted_dates', true);
        $this->putJson("/api/hr/categories/$id", [...$data, 'unrestricted_dates' => 'incorrecto'])->assertUnprocessable()->assertJsonValidationErrors('unrestricted_dates');
    }

    public function test_unrestricted_categories_allow_past_today_and_future_including_absences(): void
    {
        Sanctum::actingAs($this->worker());
        foreach ([false, true] as $absence) {
            $category = $this->category(['unrestricted_dates' => true, 'minimum_notice_days' => 30, 'is_absence' => $absence, 'maximum_past_days' => 7]);
            foreach ([today()->subYears(2), today(), today()->addYears(2)] as $date) {
                $this->postJson('/api/requests', $this->payload($category, ['start_date' => $date->toDateString(), 'end_date' => $date->toDateString()]))->assertCreated();
            }
            // La opción no elimina la coherencia del rango ni la obligatoriedad documental.
            $this->postJson('/api/requests', $this->payload($category, ['start_date' => today()->toDateString(), 'end_date' => today()->subDay()->toDateString()]))
                ->assertUnprocessable()->assertJsonValidationErrors('end_date');
            $category->update(['requires_document' => true]);
            $this->postJson('/api/requests', $this->payload($category))->assertUnprocessable()->assertJsonValidationErrors('documents');
        }
    }

    public function test_disabling_unrestricted_dates_restores_rules_and_worker_cannot_override_them(): void
    {
        Sanctum::actingAs($this->worker());
        foreach ([false, true] as $absence) {
            $category = $this->category(['unrestricted_dates' => true, 'minimum_notice_days' => 15, 'is_absence' => $absence, 'maximum_past_days' => 7]);
            $category->update(['unrestricted_dates' => false]);
            $this->postJson('/api/requests', $this->payload($category, ['start_date' => today()->subDays(30)->toDateString(),
                'end_date' => today()->subDays(29)->toDateString(), 'unrestricted_dates' => true]))
                ->assertUnprocessable()->assertJsonValidationErrors('start_date');
            $this->putJson("/api/hr/categories/{$category->id}", ['unrestricted_dates' => true])->assertForbidden();
        }
        $normal = $this->category(['minimum_notice_days' => 15]);
        $this->postJson('/api/requests', $this->payload($normal))->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $absence = $this->category(['is_absence' => true, 'maximum_past_days' => 7]);
        $this->postJson('/api/requests', $this->payload($absence, ['start_date' => today()->subDays(7)->toDateString(), 'end_date' => today()->toDateString()]))->assertCreated();
    }

    public function test_unrestricted_dates_keep_area_capacity_and_inactive_category_rules(): void
    {
        $user = $this->worker();
        $other = $this->worker('other@test.com');
        $user->worker->area->update(['max_simultaneous_permissions' => 1]);
        $category = $this->category(['unrestricted_dates' => true]);
        $date = today()->subMonths(2)->toDateString();
        LaborRequest::create(['worker_id' => $other->worker->id, 'category_id' => $category->id, 'start_date' => $date, 'end_date' => $date,
            'reason' => 'Cupo ocupado', 'status' => RequestStatus::APPROVED, 'requested_at' => now()]);
        Sanctum::actingAs($user);
        $this->postJson('/api/requests', $this->payload($category, ['start_date' => $date, 'end_date' => $date]))
            ->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $category->update(['active' => false]);
        $this->postJson('/api/requests', $this->payload($category))->assertUnprocessable()->assertJsonValidationErrors('category_id');
    }

    public function test_metadata_from_older_frontend_versions_remains_supported(): void
    {
        $user = $this->worker();
        $category = $this->category(['requires_document' => true]);
        Sanctum::actingAs($user);

        $payload = $this->payload($category);
        $metadata = $payload;
        unset($payload['category_id'], $payload['start_date'], $payload['end_date'], $payload['reason']);
        $encodedMetadata = rtrim(strtr(base64_encode(json_encode($metadata)), '+/', '-_'), '=');

        $this->post('/api/requests', array_merge($payload, [
                '_request_metadata' => $encodedMetadata,
                'documents' => [UploadedFile::fake()->create('sustento.jpg', 100, 'image/jpeg')],
            ]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.category.id', $category->id);
    }

    public function test_empty_multipart_reports_transport_failure_without_creating_a_request(): void
    {
        Sanctum::actingAs($this->worker());
        $this->post('/api/requests?ngsw-bypass=true', [], [
            'Accept' => 'application/json',
            'Content-Type' => 'multipart/form-data; boundary=test-boundary',
        ])->assertStatus(400)->assertJsonPath('code', 'EMPTY_MULTIPART')->assertJsonPath('success', false);

        $this->assertDatabaseCount('labor_requests', 0);
        $this->assertDatabaseCount('request_documents', 0);
    }

    public function test_bypass_parameter_accepts_normal_fields_and_a_2_4_mb_attachment_without_metadata(): void
    {
        Storage::fake(config('filesystems.default'));
        Sanctum::actingAs($this->worker());
        $category = $this->category(['requires_document' => true]);
        $payload = $this->payload($category, ['reason' => 'Justificación de falta médica.']);

        $this->post('/api/requests?ngsw-bypass=true', array_merge($payload, [
            'documents' => [UploadedFile::fake()->create('foto.jpg', 2458, 'image/jpeg')],
        ]), ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data; boundary=test-boundary'])
            ->assertCreated()->assertJsonPath('data.category.id', $category->id);

        $this->assertDatabaseCount('labor_requests', 1);
        $this->assertDatabaseHas('labor_requests', $payload);
        $this->assertDatabaseHas('request_documents', ['original_name' => 'foto.jpg', 'size' => 2458 * 1024]);
    }

    public function test_bypass_does_not_make_a_required_document_optional(): void
    {
        Sanctum::actingAs($this->worker());
        $category = $this->category(['requires_document' => true]);
        $this->post('/api/requests?ngsw-bypass=true', $this->payload($category), [
            'Accept' => 'application/json', 'Content-Type' => 'multipart/form-data; boundary=test-boundary',
        ])->assertUnprocessable()->assertJsonPath('success', false);

        $this->assertDatabaseCount('labor_requests', 0);
    }

    public function test_document_is_required_when_category_requires_it(): void
    {
        $user = $this->worker();
        $category = $this->category(['requires_document' => true]);
        Sanctum::actingAs($user);
        $this->postJson('/api/requests', $this->payload($category))->assertUnprocessable()->assertJsonPath('success', false);
    }

    public function test_validation_messages_are_readable_in_spanish(): void
    {
        config(['app.locale' => 'es', 'app.fallback_locale' => 'es']);
        Sanctum::actingAs($this->worker());

        $this->postJson('/api/requests', [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.category_id.0', 'El campo tipo de solicitud es obligatorio.');
    }

    public function test_document_category_accepts_valid_file(): void
    {
        $user = $this->worker();
        $category = $this->category(['requires_document' => true]);
        Sanctum::actingAs($user);
        $this->post('/api/requests', array_merge($this->payload($category), ['documents' => [UploadedFile::fake()->create('certificado.pdf', 100, 'application/pdf')]]), ['Accept' => 'application/json'])->assertCreated();
        $this->assertDatabaseCount('request_documents', 1);
    }

    public function test_document_category_accepts_mobile_image_attachments(): void
    {
        $user = $this->worker();
        $category = $this->category(['requires_document' => true]);
        Sanctum::actingAs($user);

        $this->post('/api/requests', array_merge($this->payload($category), [
            'documents' => [UploadedFile::fake()->create('sustento.webp', 100, 'image/webp')],
        ]), ['Accept' => 'application/json'])->assertCreated();

        $this->assertDatabaseHas('request_documents', ['original_name' => 'sustento.webp']);

        $this->post('/api/requests', array_merge($this->payload($category), [
            'documents' => [UploadedFile::fake()->create('sustento.heic', 100, 'image/heic')],
        ]), ['Accept' => 'application/json'])->assertCreated();

        $this->assertDatabaseHas('request_documents', ['original_name' => 'sustento.heic']);
    }

    public function test_document_download_requires_authentication_without_redirecting_to_login(): void
    {
        $user = $this->worker();
        $category = $this->category();
        $request = LaborRequest::create(['worker_id' => $user->worker->id, 'category_id' => $category->id, 'start_date' => today(), 'end_date' => today(), 'reason' => 'x', 'status' => RequestStatus::PENDING, 'requested_at' => now()]);
        $document = RequestDocument::create(['labor_request_id' => $request->id, 'original_name' => 'sustento.pdf', 'stored_name' => 'sustento.pdf', 'path' => 'request-documents/test/sustento.pdf', 'mime_type' => 'application/pdf', 'size' => 1]);

        $this->get("/api/requests/{$request->id}/documents/{$document->id}")
            ->assertUnauthorized()
            ->assertJsonPath('message', 'No autenticado');
    }

    public function test_authorized_document_download_uses_the_configured_private_disk(): void
    {
        config(['filesystems.default' => 's3']);
        Storage::fake('s3');
        $user = $this->worker();
        $category = $this->category(['requires_document' => true]);
        Sanctum::actingAs($user);

        $this->post('/api/requests', array_merge($this->payload($category), [
            'documents' => [UploadedFile::fake()->create('sustento.pdf', 10, 'application/pdf')],
        ]), ['Accept' => 'application/json'])->assertCreated();

        $document = RequestDocument::firstOrFail();
        Storage::disk('s3')->assertExists($document->path);
        $this->get("/api/requests/{$document->labor_request_id}/documents/{$document->id}")
            ->assertOk()
            ->assertDownload('sustento.pdf');

        [$hr] = $this->roles();
        Sanctum::actingAs(User::factory()->create(['role_id' => $hr->id]));
        $this->get("/api/hr/requests/{$document->labor_request_id}/documents/{$document->id}")
            ->assertOk()
            ->assertDownload('sustento.pdf');
    }

    public function test_worker_cannot_download_another_workers_document(): void
    {
        config(['filesystems.default' => 's3']);
        Storage::fake('s3');
        $owner = $this->worker();
        $category = $this->category();
        $request = LaborRequest::create(['worker_id' => $owner->worker->id, 'category_id' => $category->id, 'start_date' => today(), 'end_date' => today(), 'reason' => 'x', 'status' => RequestStatus::PENDING, 'requested_at' => now()]);
        $document = RequestDocument::create(['labor_request_id' => $request->id, 'original_name' => 'privado.pdf', 'stored_name' => 'privado.pdf', 'path' => 'request-documents/test/privado.pdf', 'mime_type' => 'application/pdf', 'size' => 1]);
        Storage::disk('s3')->put($document->path, 'privado');

        Sanctum::actingAs($this->worker('documento-ajeno@test.com'));
        $this->getJson("/api/requests/{$request->id}/documents/{$document->id}")->assertForbidden();
    }

    public function test_minimum_notice_is_enforced(): void
    {
        $user = $this->worker();
        $category = $this->category(['minimum_notice_days' => 15]);
        Sanctum::actingAs($user);
        $this->postJson('/api/requests', $this->payload($category, ['start_date' => today()->addDays(14)->toDateString()]))->assertUnprocessable();
    }

    public function test_absence_justification_accepts_dates_within_its_configured_past_limit(): void
    {
        $user = $this->worker();
        $category = $this->category([
            'is_absence' => true,
            'requires_document' => true,
            'maximum_past_days' => 7,
        ]);
        Sanctum::actingAs($user);

        $withinLimit = today()->subDays(7)->toDateString();
        $this->post('/api/requests', array_merge($this->payload($category, [
            'start_date' => $withinLimit,
            'end_date' => $withinLimit,
        ]), [
            'documents' => [UploadedFile::fake()->create('justificacion.webp', 100, 'image/webp')],
        ]), ['Accept' => 'application/json'])->assertCreated();

        $outsideLimit = today()->subDays(8)->toDateString();
        $this->post('/api/requests', array_merge($this->payload($category, [
            'start_date' => $outsideLimit,
            'end_date' => $outsideLimit,
        ]), [
            'documents' => [UploadedFile::fake()->create('justificacion.pdf', 100, 'application/pdf')],
        ]), ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('start_date');
    }

    public function test_worker_cannot_view_another_workers_request(): void
    {
        $first = $this->worker();
        $category = $this->category();
        $request = LaborRequest::create(['worker_id' => $first->worker->id, 'category_id' => $category->id, 'start_date' => today(), 'end_date' => today(), 'reason' => 'x', 'status' => RequestStatus::PENDING, 'requested_at' => now()]);
        $second = $this->worker('other@test.com');
        Sanctum::actingAs($second);
        $this->getJson("/api/requests/{$request->id}")->assertForbidden();
    }

    public function test_worker_can_cancel_pending_request(): void
    {
        $user = $this->worker();
        $category = $this->category();
        $request = LaborRequest::create(['worker_id' => $user->worker->id, 'category_id' => $category->id, 'start_date' => today(), 'end_date' => today(), 'reason' => 'x', 'status' => RequestStatus::PENDING, 'requested_at' => now()]);
        Sanctum::actingAs($user);
        $this->postJson("/api/requests/{$request->id}/cancel")->assertOk();
        $this->assertDatabaseHas('labor_requests', ['id' => $request->id, 'status' => 'CANCELADA']);
    }

    public function test_worker_cannot_access_hr_endpoints(): void
    {
        $user = $this->worker();
        Sanctum::actingAs($user);
        $this->getJson('/api/hr/dashboard')->assertForbidden();
    }

    public function test_hr_can_approve_and_worker_cannot_approve(): void
    {
        $worker = $this->worker();
        $category = $this->category();
        $request = LaborRequest::create(['worker_id' => $worker->worker->id, 'category_id' => $category->id, 'start_date' => today(), 'end_date' => today(), 'reason' => 'x', 'status' => RequestStatus::PENDING, 'requested_at' => now()]);
        Sanctum::actingAs($worker);
        $this->postJson("/api/hr/requests/{$request->id}/approve", ['observation' => 'OK'])->assertForbidden();
        [$hr] = $this->roles();
        $hrUser = User::factory()->create(['role_id' => $hr->id]);
        Sanctum::actingAs($hrUser);
        $this->postJson("/api/hr/requests/{$request->id}/approve", ['observation' => 'OK'])->assertOk();
        $this->assertDatabaseHas('labor_requests', ['id' => $request->id, 'status' => 'APROBADA']);
    }

    public function test_approval_comment_is_saved_in_history_and_visible_to_owner(): void
    {
        $worker = $this->worker();
        $other = $this->worker('other-approval@test.com');
        [$role] = $this->roles();
        $hr = User::factory()->create(['role_id' => $role->id]);
        $request = LaborRequest::create(['worker_id' => $worker->worker->id, 'category_id' => $this->category()->id,
            'start_date' => today(), 'end_date' => today(), 'reason' => 'Prueba', 'status' => RequestStatus::PENDING, 'requested_at' => now()]);
        Sanctum::actingAs($hr);
        $comment = "Aprobado.\nCoordinar la entrega de pendientes.";
        $this->postJson("/api/hr/requests/{$request->id}/approve", ['observation' => $comment])->assertOk()
            ->assertJsonPath('data.status', 'APROBADA')->assertJsonPath('data.hr_observation', $comment);
        $this->assertDatabaseHas('request_histories', ['labor_request_id' => $request->id, 'action' => 'APROBADA', 'comment' => $comment, 'user_id' => $hr->id]);
        $this->getJson("/api/hr/requests/{$request->id}")->assertOk()->assertJsonPath('data.hr_observation', $comment);
        Sanctum::actingAs($worker);
        $this->getJson("/api/requests/{$request->id}")->assertOk()->assertJsonPath('data.hr_observation', $comment);
        Sanctum::actingAs($other);
        $this->getJson("/api/requests/{$request->id}")->assertForbidden();
    }

    public function test_approval_comment_remains_optional_and_has_a_2000_character_limit(): void
    {
        $worker = $this->worker();
        [$role] = $this->roles();
        Sanctum::actingAs(User::factory()->create(['role_id' => $role->id]));
        foreach ([[], ['observation' => ''], ['observation' => null], ['observation' => str_repeat('a', 2000)]] as $payload) {
            $request = LaborRequest::create(['worker_id' => $worker->worker->id, 'category_id' => $this->category()->id,
                'start_date' => today(), 'end_date' => today(), 'reason' => 'Prueba', 'status' => RequestStatus::PENDING, 'requested_at' => now()]);
            foreach ([str_repeat('a', 2001), ['no es texto']] as $invalid) {
                $this->postJson("/api/hr/requests/{$request->id}/approve", ['observation' => $invalid])
                    ->assertUnprocessable()->assertJsonValidationErrors('observation');
                $this->assertSame(RequestStatus::PENDING, $request->fresh()->status);
            }
            $this->postJson("/api/hr/requests/{$request->id}/approve", $payload)->assertOk()->assertJsonPath('data.status', 'APROBADA');
        }
    }

    public function test_calendar_returns_only_own_approved_requests(): void
    {
        $user = $this->worker();
        $category = $this->category();
        LaborRequest::create(['worker_id' => $user->worker->id, 'category_id' => $category->id, 'start_date' => today(), 'end_date' => today(), 'reason' => 'own', 'status' => RequestStatus::APPROVED, 'requested_at' => now()]);
        $other = $this->worker('cal-other@test.com');
        LaborRequest::create(['worker_id' => $other->worker->id, 'category_id' => $category->id, 'start_date' => today(), 'end_date' => today(), 'reason' => 'other', 'status' => RequestStatus::APPROVED, 'requested_at' => now()]);
        Sanctum::actingAs($user);
        $this->getJson('/api/calendar')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_submitted_request_has_no_update_endpoint(): void
    {
        $user = $this->worker();
        $category = $this->category();
        $item = LaborRequest::create(['worker_id' => $user->worker->id, 'category_id' => $category->id, 'start_date' => today(), 'end_date' => today(), 'reason' => 'original', 'status' => RequestStatus::PENDING, 'requested_at' => now()]);
        Sanctum::actingAs($user);

        $this->putJson("/api/requests/{$item->id}", ['reason' => 'modificado'])->assertMethodNotAllowed();
        $this->assertDatabaseHas('labor_requests', ['id' => $item->id, 'reason' => 'original']);
    }

    public function test_hr_can_list_requests_from_all_workers(): void
    {
        $first = $this->worker();
        $second = $this->worker('second@test.com');
        $category = $this->category();
        foreach ([$first, $second] as $user) {
            LaborRequest::create(['worker_id' => $user->worker->id, 'category_id' => $category->id, 'start_date' => today(), 'end_date' => today(), 'reason' => 'x', 'status' => RequestStatus::PENDING, 'requested_at' => now()]);
        }
        [$hr] = $this->roles();
        Sanctum::actingAs(User::factory()->create(['role_id' => $hr->id]));

        $this->getJson('/api/hr/requests')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_hr_can_filter_and_export_request_report(): void
    {
        $worker = $this->worker();
        $category = $this->category(['name' => 'Vacaciones']);
        $matching = LaborRequest::create([
            'worker_id' => $worker->worker->id,
            'category_id' => $category->id,
            'start_date' => '2026-09-10',
            'end_date' => '2026-09-12',
            'reason' => 'Descanso anual',
            'status' => RequestStatus::APPROVED,
            'requested_at' => '2026-09-01 08:00:00',
        ]);
        LaborRequest::create([
            'worker_id' => $worker->worker->id,
            'category_id' => $category->id,
            'start_date' => '2026-10-10',
            'end_date' => '2026-10-11',
            'reason' => 'Otro periodo',
            'status' => RequestStatus::PENDING,
            'requested_at' => '2026-10-01 08:00:00',
        ]);
        [$hr] = $this->roles();
        Sanctum::actingAs(User::factory()->create(['role_id' => $hr->id]));

        $query = '?from=2026-09-01&to=2026-09-30&worker_id='.$worker->worker->id.'&category_id='.$category->id.'&status=APROBADA';
        $this->getJson('/api/hr/reports/requests'.$query)
            ->assertOk()
            ->assertJsonPath('data.summary.total', 1)
            ->assertJsonPath('data.summary.approved', 1)
            ->assertJsonPath('data.items.0.id', $matching->id);

        $response = $this->get('/api/hr/reports/requests/export'.$query);
        $response->assertOk()->assertDownload();
        $file = $response->baseResponse->getFile()->getPathname();
        $this->assertSame('PK', file_get_contents($file, false, null, 0, 2));
        $zip = new \ZipArchive;
        $zip->open($file);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertStringContainsString('Trabajador', $sheet);
        $this->assertStringContainsString('Periodo', $sheet);
        $this->assertStringContainsString('Solicitada', $sheet);
        $this->assertStringContainsString('width="34"', $sheet);
        foreach (['Área', 'Periodo inicio', 'Periodo fin', '10/09/2026', '12/09/2026', 'TI', 'Motivo', 'Estado'] as $value) {
            $this->assertStringContainsString($value, $sheet);
        }
        $this->assertStringContainsString('autoFilter ref="A1:H2"', $sheet);
        $this->assertStringNotContainsString('10/10/2026', $sheet);
        $this->assertStringNotContainsString('01/09/2026', $sheet);
    }

    public function test_monthly_worker_and_area_limits_do_not_block_new_permission_requests(): void
    {
        $first = $this->worker();
        $category = $this->category();
        $first->worker->update(['monthly_permission_limit' => 1]);
        Sanctum::actingAs($first);
        $this->postJson('/api/requests', $this->payload($category))->assertCreated();
        $this->postJson('/api/requests', $this->payload($category, ['end_date' => today()->addDays(5)->toDateString()]))
            ->assertCreated();

        $first->worker->update(['monthly_permission_limit' => null]);
        $first->worker->area->update(['monthly_permission_limit' => 1]);
        $second = $this->worker('area-limit@test.com');
        Sanctum::actingAs($second);
        $this->postJson('/api/requests', $this->payload($category))->assertCreated();
    }

    public function test_hr_can_get_approved_and_rejected_request_analytics(): void
    {
        $worker = $this->worker();
        $categories = [$this->category(['name' => 'Permiso']), $this->category(['name' => 'Justificación'])];
        foreach ($categories as $index => $category) {
            LaborRequest::create([
                'worker_id' => $worker->worker->id,
                'category_id' => $category->id,
                'start_date' => '2026-09-10',
                'end_date' => '2026-09-10',
                'reason' => 'Prueba',
                'status' => $index === 0 ? RequestStatus::APPROVED : RequestStatus::REJECTED,
                'requested_at' => '2026-09-01 08:00:00',
            ]);
        }
        [$hr] = $this->roles();
        Sanctum::actingAs(User::factory()->create(['role_id' => $hr->id]));

        $this->getJson('/api/hr/analytics/requests?from=2026-09-01&to=2026-09-30&worker_id='.$worker->worker->id)
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.approved', 1)
            ->assertJsonPath('data.rejected', 1);

        $this->getJson('/api/hr/analytics/requests?from=2026-08-01&to=2026-08-31&worker_id='.$worker->worker->id)
            ->assertOk()
            ->assertJsonPath('data.total', 0);

        $this->getJson('/api/hr/analytics/requests?from=2026-09-10&to=2026-09-10&worker_id='.$worker->worker->id)
            ->assertOk()
            ->assertJsonPath('data.total', 2);
    }
}
