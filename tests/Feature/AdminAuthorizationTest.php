<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    /* =====================================
       Tesztadatbázis biztonsági ellenőrzése
       ===================================== */

    protected function beforeRefreshingDatabase(): void
    {
        if (
            !app()->environment('testing') ||
            DB::connection()->getDriverName() !== 'sqlite' ||
            DB::connection()->getDatabaseName() !== ':memory:'
        ) {
            throw new \RuntimeException(
                'A teszt csak memóriában tárolt SQLite adatbázison futtatható.'
            );
        }
    }

    /* =====================================
       1. Nyilvános gyűjteményi útvonalak
       ===================================== */

    public function test_guest_can_view_collection(): void
    {
        $this->getJson('/api/cards')
            ->assertOk();

        $this->getJson('/api/cards/for-sale')
            ->assertOk();
    }

    /* =====================================
       2. Látogató nem módosíthat paklikat
       ===================================== */

    public function test_guest_cannot_modify_cards(): void
    {
        $this->postJson('/api/cards', [])
            ->assertUnauthorized();

        $this->putJson('/api/cards/TEST-ID', [])
            ->assertUnauthorized();

        $this->patchJson('/api/cards/TEST-ID', [])
            ->assertUnauthorized();

        $this->deleteJson('/api/cards/TEST-ID')
            ->assertUnauthorized();
    }

    /* =====================================
       3. Normál felhasználó nem módosíthat
       ===================================== */

    public function test_regular_user_cannot_modify_cards(): void
    {
        $user = User::factory()->create([
            'is_admin' => false,
        ]);

        $this->actingAs($user, 'web');

        $this->postJson('/api/cards', [])
            ->assertForbidden();

        $this->putJson('/api/cards/TEST-ID', [])
            ->assertForbidden();

        $this->patchJson('/api/cards/TEST-ID', [])
            ->assertForbidden();

        $this->deleteJson('/api/cards/TEST-ID')
            ->assertForbidden();
    }

    /* =====================================
       4. Adminisztrátor jogosultsága
       ===================================== */

    public function test_admin_can_access_protected_routes(): void
    {
        $admin = User::factory()->create([
            'is_admin' => true,
        ]);

        $this->actingAs($admin, 'web');

        $this->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('is_admin', true);

        // A jogosultság megfelelő,
        // ezért a kérés eljut a validációig.

        $this->postJson('/api/cards', [])
            ->assertUnprocessable();

        // Nem létező pakli esetén 404-es
        // választ kell kapnunk.

        $this->putJson('/api/cards/TEST-ID', [])
            ->assertNotFound();

        $this->patchJson('/api/cards/TEST-ID', [])
            ->assertNotFound();

        $this->deleteJson('/api/cards/TEST-ID')
            ->assertNotFound();
    }

    /* =====================================
       5. Adminisztrátori bejelentkezés
       ===================================== */

    public function test_admin_can_log_in(): void
    {
        $admin = User::factory()->create([
            'is_admin' => true,
            'password' => Hash::make(
                'Temporary-test-password-123!'
            ),
        ]);

        $this->postJson('/login', [
            'email' => $admin->email,
            'password' => 'Temporary-test-password-123!',
        ])->assertNoContent();

        $this->assertAuthenticatedAs($admin, 'web');
    }

    /* =====================================
       6. Adminisztrátori kijelentkezés
       ===================================== */

    public function test_admin_can_log_out(): void
    {
        $admin = User::factory()->create([
            'is_admin' => true,
        ]);

        $this->actingAs($admin, 'web');

        $this->postJson('/logout')
            ->assertNoContent();

        $this->assertGuest('web');
    }

    /* =====================================
       7. Felhasználói adatok védelme
       ===================================== */

    public function test_guest_cannot_access_user_data(): void
    {
        $this->getJson('/api/user')
            ->assertUnauthorized();
    }
}
