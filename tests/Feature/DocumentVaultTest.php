<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\Document;
use App\Models\DocumentAccessGrant;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentVaultTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role): User
    {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);

        $user = User::factory()->create([
            'role'   => $role,
            'status' => 'ACTIVE',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function makeTask(User $customer, ?User $agent = null): Task
    {
        $category = ServiceCategory::factory()->create();
        $service = Service::factory()->create([
            'service_category_id' => $category->id,
            'is_active'           => true,
        ]);

        return Task::factory()->create([
            'user_id'    => $customer->id,
            'service_id' => $service->id,
            'agent_id'   => $agent?->id,
            'status'     => $agent ? TaskStatus::ASSIGNED->value : TaskStatus::NEW->value,
        ]);
    }

    #[Test]
    public function test_customer_can_upload_standalone_document_to_private_vault(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $customer = $this->makeUser(UserRole::CUSTOMER->value);

        $response = $this->actingAs($customer)->postJson('/api/v1/documents', [
            'file'          => UploadedFile::fake()->create('national-id.pdf', 512, 'application/pdf'),
            'document_type' => 'NID',
            'expiry_date'   => now()->addYears(5)->toDateString(),
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('document.document_type', 'NID')
            ->assertJsonPath('document.file_name', 'national-id.pdf')
            ->assertJsonPath('document.is_verified', false);

        $doc = Document::firstOrFail();

        $this->assertEquals('local', $doc->disk);
        $this->assertGreaterThan(0, $doc->file_size);
        Storage::disk('local')->assertExists($doc->storage_path);
        // Must NEVER exist on public disk
        Storage::disk('public')->assertMissing($doc->storage_path);
        // Stored filename must be randomized, not original filename
        $this->assertStringNotContainsString('national-id', $doc->storage_path);

        // Signed temporary URL returned
        $url = $response->json('document.url');
        $this->assertStringContainsString('/api/v1/documents/' . $doc->id . '/stream', $url);
        $this->assertStringContainsString('signature=', $url);

        // Audit log recorded
        $this->assertDatabaseHas('document_access_logs', [
            'document_id' => $doc->id,
            'user_id'     => $customer->id,
            'action'      => 'UPLOADED',
        ]);
    }

    #[Test]
    public function test_upload_rejects_disallowed_mime_types_and_oversized_files(): void
    {
        Storage::fake('local');

        $customer = $this->makeUser(UserRole::CUSTOMER->value);

        $this->actingAs($customer)->postJson('/api/v1/documents', [
            'file'          => UploadedFile::fake()->create('script.txt', 100, 'text/plain'),
            'document_type' => 'NID',
        ])->assertStatus(422)
          ->assertJsonValidationErrors(['file']);

        $this->actingAs($customer)->postJson('/api/v1/documents', [
            'file'          => UploadedFile::fake()->create('huge.pdf', 11000, 'application/pdf'),
            'document_type' => 'Passport',
        ])->assertStatus(422)
          ->assertJsonValidationErrors(['file']);
    }

    #[Test]
    public function test_customer_cannot_attach_document_to_another_customers_task(): void
    {
        Storage::fake('local');

        $customer1 = $this->makeUser(UserRole::CUSTOMER->value);
        $customer2 = $this->makeUser(UserRole::CUSTOMER->value);
        $task = $this->makeTask($customer1);

        $this->actingAs($customer2)->postJson('/api/v1/documents', [
            'file'          => UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf'),
            'document_type' => 'NID',
            'task_id'       => $task->id,
        ])->assertStatus(403);
    }

    #[Test]
    public function test_document_listing_is_scoped_by_role(): void
    {
        Storage::fake('local');

        $customer1 = $this->makeUser(UserRole::CUSTOMER->value);
        $customer2 = $this->makeUser(UserRole::CUSTOMER->value);
        $agent     = $this->makeUser(UserRole::AGENT->value);
        $admin     = $this->makeUser(UserRole::ADMIN->value);

        $assignedTask = $this->makeTask($customer1, $agent);

        $docOnAssignedTask = Document::factory()->create([
            'user_id' => $customer1->id,
            'task_id' => $assignedTask->id,
        ]);
        $standaloneDoc = Document::factory()->create([
            'user_id' => $customer1->id,
            'task_id' => null,
        ]);
        $otherCustomerDoc = Document::factory()->create([
            'user_id' => $customer2->id,
            'task_id' => null,
        ]);

        // Customer 1 sees 2 own docs
        $res1 = $this->actingAs($customer1)->getJson('/api/v1/documents')->assertStatus(200);
        $this->assertCount(2, $res1->json('data'));

        // Agent initially sees only assigned task doc (1), NOT standaloneDoc or otherCustomerDoc
        $resAgent = $this->actingAs($agent)->getJson('/api/v1/documents')->assertStatus(200);
        $this->assertCount(1, $resAgent->json('data'));
        $this->assertEquals($docOnAssignedTask->id, $resAgent->json('data.0.id'));

        // Grant explicit access to standaloneDoc -> Agent now sees 2 docs
        DocumentAccessGrant::create([
            'document_id' => $standaloneDoc->id,
            'agent_id'    => $agent->id,
            'task_id'     => $assignedTask->id,
            'expires_at'  => now()->addDay(),
        ]);

        $resAgentAfter = $this->actingAs($agent)->getJson('/api/v1/documents')->assertStatus(200);
        $this->assertCount(2, $resAgentAfter->json('data'));

        // Admin sees all 3 docs
        $resAdmin = $this->actingAs($admin)->getJson('/api/v1/documents')->assertStatus(200);
        $this->assertEquals(3, $resAdmin->json('meta.total'));
        $this->assertNotNull($otherCustomerDoc->id);
    }

    #[Test]
    public function test_signed_url_streams_private_file_and_rejects_tampered_or_expired_signatures(): void
    {
        Storage::fake('local');

        $customer = $this->makeUser(UserRole::CUSTOMER->value);
        $other    = $this->makeUser(UserRole::CUSTOMER->value);

        $upload = $this->actingAs($customer)->postJson('/api/v1/documents', [
            'file'          => UploadedFile::fake()->create('passport.pdf', 200, 'application/pdf'),
            'document_type' => 'Passport',
        ])->assertStatus(201);

        $docId = $upload->json('document.id');

        // Another customer cannot request a signed URL
        $this->actingAs($other)->getJson("/api/v1/documents/{$docId}/signed-url")
            ->assertStatus(403);

        // Owner requests signed URL
        $signedRes = $this->actingAs($customer)->getJson("/api/v1/documents/{$docId}/signed-url?download=1")
            ->assertStatus(200);

        $signedUrl = $signedRes->json('url');

        // Unsigned direct hit is rejected (403)
        $this->get("/api/v1/documents/{$docId}/stream")->assertStatus(403);

        // Tampered signature is rejected (403)
        $this->get($signedUrl . 'tampered')->assertStatus(403);

        // Expired signature is rejected (403)
        $expiredUrl = URL::temporarySignedRoute('documents.stream', now()->subMinute(), [
            'document' => $docId,
            'uid'      => $customer->id,
        ]);
        $this->get($expiredUrl)->assertStatus(403);

        // Valid signed URL streams file (200) and logs DOWNLOADED
        $streamRes = $this->get($signedUrl);
        $streamRes->assertStatus(200);

        $this->assertDatabaseHas('document_access_logs', [
            'document_id' => $docId,
            'user_id'     => $customer->id,
            'action'      => 'DOWNLOADED',
        ]);
    }

    #[Test]
    public function test_authenticated_download_and_access_logs_enforce_permissions(): void
    {
        Storage::fake('local');

        $customer = $this->makeUser(UserRole::CUSTOMER->value);
        $other    = $this->makeUser(UserRole::CUSTOMER->value);
        $agent    = $this->makeUser(UserRole::AGENT->value);
        $admin    = $this->makeUser(UserRole::ADMIN->value);

        $task = $this->makeTask($customer, $agent);

        $upload = $this->actingAs($customer)->postJson('/api/v1/documents', [
            'file'          => UploadedFile::fake()->create('nid-front.jpg', 200, 'image/jpeg'),
            'document_type' => 'NID',
            'task_id'       => $task->id,
        ])->assertStatus(201);

        $docId = $upload->json('document.id');

        // Assigned agent can download
        $this->actingAs($agent)->get("/api/v1/documents/{$docId}/download")
            ->assertStatus(200);

        // Unrelated customer cannot download
        $this->actingAs($other)->get("/api/v1/documents/{$docId}/download")
            ->assertStatus(403);

        // Owner and admin can view access logs; agent & other customer cannot
        $this->actingAs($customer)->getJson("/api/v1/documents/{$docId}/logs")
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 2); // UPLOADED + DOWNLOADED

        $this->actingAs($admin)->getJson("/api/v1/documents/{$docId}/logs")
            ->assertStatus(200);

        $this->actingAs($agent)->getJson("/api/v1/documents/{$docId}/logs")
            ->assertStatus(403);

        $this->actingAs($other)->getJson("/api/v1/documents/{$docId}/logs")
            ->assertStatus(403);
    }

    #[Test]
    public function test_only_staff_can_verify_document(): void
    {
        Storage::fake('local');

        $customer   = $this->makeUser(UserRole::CUSTOMER->value);
        $agent      = $this->makeUser(UserRole::AGENT->value);
        $operations = $this->makeUser(UserRole::OPERATIONS->value);

        $doc = Document::factory()->create([
            'user_id'     => $customer->id,
            'is_verified' => false,
        ]);

        $this->actingAs($customer)->postJson("/api/v1/documents/{$doc->id}/verify", [
            'is_verified' => true,
        ])->assertStatus(403);

        $this->actingAs($agent)->postJson("/api/v1/documents/{$doc->id}/verify", [
            'is_verified' => true,
        ])->assertStatus(403);

        $this->actingAs($operations)->postJson("/api/v1/documents/{$doc->id}/verify", [
            'is_verified' => true,
        ])->assertStatus(200)
          ->assertJsonPath('document.is_verified', true);

        $this->assertDatabaseHas('document_access_logs', [
            'document_id' => $doc->id,
            'user_id'     => $operations->id,
            'action'      => 'VERIFIED',
        ]);
    }

    #[Test]
    public function test_owner_can_delete_document_and_physical_file_is_removed(): void
    {
        Storage::fake('local');

        $customer = $this->makeUser(UserRole::CUSTOMER->value);
        $other    = $this->makeUser(UserRole::CUSTOMER->value);

        $upload = $this->actingAs($customer)->postJson('/api/v1/documents', [
            'file'          => UploadedFile::fake()->create('certificate.pdf', 150, 'application/pdf'),
            'document_type' => 'Academic Certificate',
        ])->assertStatus(201);

        $doc = Document::findOrFail($upload->json('document.id'));
        Storage::disk('local')->assertExists($doc->storage_path);

        // Other customer cannot delete
        $this->actingAs($other)->deleteJson("/api/v1/documents/{$doc->id}")
            ->assertStatus(403);

        // Owner deletes document
        $this->actingAs($customer)->deleteJson("/api/v1/documents/{$doc->id}")
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('documents', ['id' => $doc->id]);
        Storage::disk('local')->assertMissing($doc->storage_path);
    }

    #[Test]
    public function test_unauthenticated_user_cannot_access_document_vault(): void
    {
        $this->getJson('/api/v1/documents')->assertStatus(401);
        $this->postJson('/api/v1/documents', [])->assertStatus(401);
    }
}
