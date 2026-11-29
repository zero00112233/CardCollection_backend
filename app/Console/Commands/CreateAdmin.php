<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class CreateAdmin extends Command
{
    protected $signature = 'admin:create';

    protected $description =
        'Adminisztrátori fiók létrehozása';

    public function handle(): int
    {
        $this->info('Adminisztrátori fiók létrehozása');

        // Név és e-mail-cím bekérése

        $name = trim((string) $this->ask('Név'));

        $email = strtolower(
            trim((string) $this->ask('E-mail-cím'))
        );

        // Adatok ellenőrzése

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
        ], [
            'name' => [
                'required',
                'string',
                'max:255'
            ],
            'email' => [
                'required',
                'email',
                'max:255',
                'unique:users,email'
            ],
        ], [
            'name.required' =>
                'A név megadása kötelező.',

            'email.required' =>
                'Az e-mail-cím megadása kötelező.',

            'email.email' =>
                'Érvénytelen e-mail-cím.',

            'email.unique' =>
                'Ezzel az e-mail-címmel már létezik felhasználó.',
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        // Jelszó bekérése rejtett módon

        $password = $this->secret(
            'Jelszó (legalább 15 karakter)',
            false
        );

        if (
            !is_string($password) ||
            mb_strlen($password) < 15 ||
            strlen($password) > 72 ||
            str_contains($password, "\0")
        ) {
            $this->error(
                'A jelszó legalább 15 karakter és legfeljebb 72 bájt lehet.'
            );

            return self::FAILURE;
        }

        // Jelszó megerősítése

        $passwordConfirmation = $this->secret(
            'Jelszó megerősítése',
            false
        );

        if ($password !== $passwordConfirmation) {
            $this->error(
                'A két jelszó nem egyezik meg.'
            );

            return self::FAILURE;
        }

        // Létrehozás megerősítése

        if (!$this->confirm(
            "Létrehozod az adminisztrátori fiókot: {$email}?"
        )) {
            $this->warn('A művelet megszakítva.');

            return self::FAILURE;
        }

        // Adminisztrátori fiók mentése

        $user = new User();

        $user->name = $name;
        $user->email = $email;
        $user->password = Hash::make($password);
        $user->is_admin = true;

        $user->save();

        // Sikeres létrehozás

        $this->newLine();

        $this->info(
            'Az adminisztrátori fiók sikeresen létrejött!'
        );

        $this->table(
            ['Tulajdonság', 'Érték'],
            [
                ['Azonosító', $user->id],
                ['Név', $user->name],
                ['E-mail', $user->email],
                ['Jogosultság', 'Adminisztrátor'],
            ]
        );

        return self::SUCCESS;
    }
}
