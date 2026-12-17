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
        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
            'registration_key' => ['required', 'string', 'uuid'],
        ])->validate();

        return DB::transaction(function () use ($input): User {
            $registrationKey = RegistrationKey::query()
                ->where('key', $input['registration_key'])
                ->lockForUpdate()
                ->first();

            if ($registrationKey === null || $registrationKey->used_at !== null) {
                throw ValidationException::withMessages([
                    'registration_key' => ['Podany klucz rejestracji jest nieprawidłowy lub został już wykorzystany.'],
                ]);
            }

            $user = User::create([
                'name' => $input['name'],
                'email' => $input['email'],
                'password' => $input['password'],
            ]);

            $registrationKey->update([
                'used_by_user_id' => $user->id,
                'used_at' => now(),
            ]);

            return $user;
        });
    }
}
