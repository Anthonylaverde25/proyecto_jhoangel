<?php

declare(strict_types=1);

namespace App\Application\UseCases\Auth;

use App\Core\Exceptions\DomainException;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * The signed-in user replaces their own password. It also ends a provisional password (an account
 * created by the owner or the administrator), the only way out of that state.
 */
final class ChangeOwnPasswordUseCase
{
    public function __invoke(int $userId, string $currentPassword, string $newPassword): void
    {
        $user = User::findOrFail($userId);

        if (!Hash::check($currentPassword, (string) $user->password)) {
            throw new DomainException('La clave actual no es correcta.');
        }

        if (Hash::check($newPassword, (string) $user->password)) {
            throw new DomainException('La clave nueva tiene que ser distinta de la actual.');
        }

        $user->forceFill([
            'password' => Hash::make($newPassword),
            'must_change_password' => false,
        ])->save();
    }
}
