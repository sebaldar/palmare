<?php

declare(strict_types=1);

namespace App\Validation;

use App\Exception\ValidationException;
use App\Http\Request;

final class LoginRequestValidator
{
    /**
     * @return array{email: string, password: string}
     */
    public function validate(Request $request): array
    {
        $email = $request->input('email');
        $password = $request->input('password');

        if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ValidationException('Email non valida.');
        }

        if (!is_string($password) || $password === '') {
            throw new ValidationException('Password non valida.');
        }

        return ['email' => $email, 'password' => $password];
    }
}
