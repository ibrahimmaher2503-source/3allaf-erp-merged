<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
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
        $input['username'] = User::normalizeUsername($input['username'] ?? '');

        Validator::make(
            $input,
            [
                ...$this->profileRules(),
                'username' => ['required', 'string', 'min:3', 'max:50', 'regex:'.User::USERNAME_REGEX, Rule::unique(User::class, 'username')],
                'password' => $this->passwordRules(),
            ],
            [
                'username.regex' => __(User::USERNAME_RULE_MESSAGE),
            ],
        )->validate();

        return User::create([
            'name' => $input['name'],
            'username' => $input['username'],
            'email' => $input['email'],
            'password' => $input['password'],
        ]);
    }
}
