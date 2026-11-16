<?php

namespace App\Support;

use App\Models\DeletedRecord;
use App\Models\Office;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * The recycle bin (deleted_records). Model events (AppServiceProvider) copy every deleted account, proposal and
 * college/office here, whichever screen or API deleted it; restoring brings it back:
 *  - accounts and proposals are soft-deleted, so they are simply restored (accounts come back pending);
 *  - colleges/offices are deleted for real, so they are recreated from the copy with their old id.
 */
class RecycleBin
{
    /** @var array<string, class-string<Model>> */
    public const TYPES = [
        'user' => User::class,
        'proposal' => Proposal::class,
        'office' => Office::class,
    ];

    /** Never copied: secrets have no business in a recycle bin. */
    private const SECRET_COLUMNS = ['password', 'remember_token'];

    public static function record(Model $model): void
    {
        $type = array_search($model::class, self::TYPES, true);
        if ($type === false) {
            return;
        }

        DeletedRecord::create([
            'record_type' => $type,
            'record_id' => $model->getKey(),
            'label' => self::label($model),
            'snapshot' => Arr::except($model->getAttributes(), self::SECRET_COLUMNS),
            'deleted_by' => auth()->id(),
            'deleted_at' => now(),
        ]);
    }

    /**
     * Close the open entries of a record that is back (restored here, or from Users → Deleted).
     */
    public static function markRestored(Model $model): void
    {
        $type = array_search($model::class, self::TYPES, true);
        if ($type === false) {
            return;
        }

        DeletedRecord::where('record_type', $type)
            ->where('record_id', $model->getKey())
            ->whereNull('restored_at')
            ->update(['restored_at' => now(), 'restored_by' => auth()->id()]);
    }

    /**
     * Bring the record of a bin entry back. Returns the message for the administrator.
     *
     * @throws ValidationException
     */
    public function restore(DeletedRecord $entry): string
    {
        if ($entry->restored_at !== null) {
            throw self::refuse("{$entry->label} was already restored.");
        }

        $message = match ($entry->record_type) {
            'user' => $this->restoreUser($entry),
            'proposal' => $this->restoreProposal($entry),
            'office' => $this->restoreOffice($entry),
            default => throw self::refuse('This kind of record cannot be restored.'),
        };

        Audit::log('record_restored', "Restored {$entry->record_type} \"{$entry->label}\" from the recycle bin");

        return $message;
    }

    private function restoreUser(DeletedRecord $entry): string
    {
        $user = User::withTrashed()->find($entry->record_id);
        if ($user === null) {
            throw self::refuse("{$entry->label} was permanently removed and cannot be restored.");
        }
        if (! $user->trashed()) {
            self::markRestored($user);
            throw self::refuse("{$entry->label} was already restored.");
        }

        // Like Users → Restore: back as pending, so signing in again needs a fresh approval.
        $user->restore();
        $user->forceFill(['is_active' => false])->save();

        return "{$user->name} was restored as pending. Approve the account to let them sign in again.";
    }

    private function restoreProposal(DeletedRecord $entry): string
    {
        $proposal = Proposal::withTrashed()->find($entry->record_id);
        if ($proposal === null) {
            throw self::refuse("\"{$entry->label}\" was permanently removed and cannot be restored.");
        }
        if (! $proposal->trashed()) {
            self::markRestored($proposal);
            throw self::refuse("\"{$entry->label}\" was already restored.");
        }

        $proposal->restore();

        return "\"{$proposal->title}\" was restored.";
    }

    private function restoreOffice(DeletedRecord $entry): string
    {
        $copy = $entry->snapshot;

        if (Office::whereKey($entry->record_id)->exists()) {
            throw self::refuse("{$entry->label} was already restored.");
        }
        if (Office::where('code', $copy['code'])->exists()) {
            throw self::refuse("Another college or office now uses the code {$copy['code']}. Rename it first, then restore.");
        }
        if (Office::where('name', $copy['name'])->exists()) {
            throw self::refuse("Another college or office is now named {$copy['name']}. Rename it first, then restore.");
        }

        $office = (new Office)->forceFill(Arr::only($copy, ['id', 'name', 'code', 'is_active', 'created_at', 'updated_at']));
        $office->save();
        self::markRestored($office);

        return "{$entry->label} was restored.";
    }

    private static function label(Model $model): string
    {
        return match (true) {
            $model instanceof User => "{$model->name} ({$model->email})",
            $model instanceof Proposal => (string) $model->title,
            $model instanceof Office => "{$model->code} – {$model->name}",
            default => class_basename($model)." #{$model->getKey()}",
        };
    }

    private static function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['record' => $message]);
    }
}
