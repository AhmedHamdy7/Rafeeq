<?php

namespace App\Domains\Identity\Actions;

use App\Domains\Card\Support\UserState;
use App\Domains\Identity\Enums\PhotoStatus;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Verification\Support\DocumentStorage;
use App\Domains\Verification\Support\SquareJpeg;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class ProfilePhotoAction
{
    public function __construct(private DocumentStorage $storage) {}

    public function upload(User $user, UploadedFile $file): User
    {
        $square = SquareJpeg::from((string) $file->get());

        if ($square === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, fields: ['photo' => [__('validation.image', ['attribute' => 'photo'])]]);
        }

        $disk = $this->storage->disk();
        $path = sprintf('users/%s/photo-%s.jpg', $user->getKey(), Str::ulid());
        $disk->put($path, $square);
        $previous = $user->photo_path;

        DB::transaction(function () use ($user, $path): void {
            $user->forceFill([
                'photo_path' => $path,
                'photo_status' => PhotoStatus::Pending,
                'photo_rejection_reason' => null,
                'photo_submitted_at' => now(),
                'photo_checked_at' => null,
            ])->save();

            UserState::bump([(string) $user->id]);
        });

        if ($previous !== null && $previous !== $path && $disk->exists($previous)) {
            $disk->delete($previous);
        }

        return $user->refresh();
    }

    public function remove(User $user): void
    {
        $path = $user->photo_path;

        DB::transaction(function () use ($user): void {
            $user->forceFill(['photo_path' => null, 'photo_status' => null, 'photo_rejection_reason' => null, 'photo_submitted_at' => null, 'photo_checked_at' => null])->save();
            UserState::bump([(string) $user->id]);
        });

        if ($path !== null && $this->storage->disk()->exists($path)) {
            $this->storage->disk()->delete($path);
        }
    }

    public function approve(User $user): void
    {
        $this->decide($user, PhotoStatus::Approved, null);
    }

    public function reject(User $user, string $reason): void
    {
        $this->decide($user, PhotoStatus::Rejected, $reason);
    }

    private function decide(User $user, PhotoStatus $status, ?string $reason): void
    {
        if ($user->photo_status === null || ! $user->photo_status->canTransitionTo($status)) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        DB::transaction(function () use ($user, $status, $reason): void {
            $user->forceFill(['photo_status' => $status, 'photo_rejection_reason' => $reason, 'photo_checked_at' => now()])->save();
            UserState::bump([(string) $user->id]);
        });
    }
}
