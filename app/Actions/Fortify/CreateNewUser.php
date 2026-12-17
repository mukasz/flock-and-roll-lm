<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\RegistrationKey;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        $this->validateInput($input);

        return DB::transaction(function () use ($input): User {
            $registrationKey = $this->ensureRegistrationKeyIsAvailable(
                $this->findRegistrationKeyForUpdate($input['registration_key'])
            );

            $user = $this->createUser($input);
            $this->markRegistrationKeyAsUsed($registrationKey, $user);

            return $user;
        });
    }

    /**
     * @param  array<string, string>  $input
     */
    private function validateInput(array $input): void
    {
        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
            'registration_key' => ['required', 'string', 'uuid'],
        ])->validate();
    }

    private function findRegistrationKeyForUpdate(string $key): ?RegistrationKey
    {
        return RegistrationKey::query()
            ->where('key', $key)
            ->lockForUpdate()
            ->first();
    }

    private function ensureRegistrationKeyIsAvailable(?RegistrationKey $registrationKey): RegistrationKey
    {
        if ($registrationKey === null || $registrationKey->used_at !== null) {
            throw ValidationException::withMessages([
                'registration_key' => ['Podany klucz rejestracji jest nieprawidłowy lub został już wykorzystany.'],
            ]);
        }

        return $registrationKey;
    }

    /**
     * @param  array<string, string>  $input
     */
    private function createUser(array $input): User
    {
        return User::create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => $input['password'],
        ]);
    }

    private function markRegistrationKeyAsUsed(RegistrationKey $registrationKey, User $user): void
    {
        $registrationKey->update([
            'used_by_user_id' => $user->id,
            'used_at' => now(),
        ]);
    }
}
