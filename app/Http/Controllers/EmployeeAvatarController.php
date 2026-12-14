<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\AvatarThumbnail;
use Modules\Hr\Models\Employee;
use Symfony\Component\HttpFoundation\Response;

class EmployeeAvatarController extends Controller
{
    /**
     * Stream an employee's photo, decrypted from the hub's file store or read
     * from the HR originals (Employee::avatarBytes).
     *
     * HR treats staff photos as protection-sensitive and never puts them at a
     * guessable public URL, so tracking reads the file itself and hands it only
     * to signed-in users, as a small cached thumbnail (AvatarThumbnail) when
     * the file is an image GD can read, else as the original. An employee with
     * no photo, or whose file is missing, gets HR's default picture.
     */
    public function __invoke(int $employee): Response
    {
        $avatar = Employee::avatarOf($employee);
        $bytes = $avatar === null ? null : Employee::avatarBytes($employee);

        if ($avatar === null || $bytes === null) {
            return response()
                ->file(public_path(Employee::DefaultAvatar), ['Cache-Control' => 'private, max-age=300']);
        }

        $thumbnail = AvatarThumbnail::pathFor($avatar['path'], $avatar['version'], $bytes);

        if ($thumbnail !== null) {
            return response()->file($thumbnail, [
                'Content-Type' => 'image/jpeg',
                'Cache-Control' => 'private, max-age=86400',
                'X-Content-Type-Options' => 'nosniff',
            ])->setPrivate();
        }

        return response()->stream(function () use ($bytes): void {
            echo $bytes;
        }, 200, [
            'Content-Type' => $avatar['mime'],
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ]);
    }
}
