<?php

namespace Tests\Feature\Auth;

use App\Models\RegistrationKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Fortify\Features;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::registration());
    }

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get(route('register'));

        $response->assertOk()
            ->assertSee('max-w-[360px]', false)
            ->assertSee('name="registration_key"', false)
            ->assertSee('Klucz rejestracji (UUID)')
            ->assertSee('data-test="login-link"', false)
            ->assertSee(route('login'), false)
            ->assertSee('Masz już konto?')
            ->assertSee('Zaloguj się');
    }

    public function test_new_users_can_register_with_valid_unused_key(): void
    {
        $registrationKey = RegistrationKey::create([
            'key' => (string) Str::uuid(),
            'note' => 'Klucz testowy',
        ]);

        $response = $this->post(route('register.store'), [
            'name' => 'John Doe',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'registration_key' => $registrationKey->key,
        ]);

        $response->assertSessionHasNoErrors()
            ->assertRedirect(route('lobby', absolute: false));

        $this->assertAuthenticated();

        $user = User::where('email', 'test@example.com')->firstOrFail();
        $registrationKey->refresh();

        $this->assertSame($user->id, $registrationKey->used_by_user_id);
        $this->assertNotNull($registrationKey->used_at);
    }

    public function test_registration_fails_without_registration_key(): void
    {
        $response = $this->post(route('register.store'), [
            'name' => 'John Doe',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response->assertSessionHasErrors('registration_key');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);
    }

    public function test_registration_fails_with_invalid_uuid_format(): void
    {
        $response = $this->post(route('register.store'), [
            'name' => 'John Doe',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'registration_key' => 'not-a-valid-uuid',
        ]);

        $response->assertSessionHasErrors('registration_key');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);
    }

    public function test_registration_fails_with_non_existent_uuid(): void
    {
        $response = $this->post(route('register.store'), [
            'name' => 'John Doe',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'registration_key' => (string) Str::uuid(),
        ]);

        $response->assertSessionHasErrors('registration_key');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);
    }

    public function test_registration_fails_with_already_used_key(): void
    {
        $existingUser = User::factory()->create();
        $registrationKey = RegistrationKey::create([
            'key' => (string) Str::uuid(),
            'used_by_user_id' => $existingUser->id,
            'used_at' => now()->subHour(),
        ]);

        $response = $this->post(route('register.store'), [
            'name' => 'Second User',
            'email' => 'second@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'registration_key' => $registrationKey->key,
        ]);

        $response->assertSessionHasErrors('registration_key');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'second@example.com']);

        $registrationKey->refresh();
        $this->assertSame($existingUser->id, $registrationKey->used_by_user_id);
    }
}
