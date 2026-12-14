<?php

namespace App\Services;

use App\Models\ChecklistItem;
use App\Models\ClientUser;
use App\Models\Document;
use App\Models\FormBuilderQuestion;
use App\Models\Logo;
use App\Models\LogoExtra;
use App\Models\Picture;
use App\Models\PictureExtra;
use App\Models\Profile;
use App\Models\ProfileContact;
use App\Models\Video;
use App\Models\Weblink;
use App\Support\PublicMediaPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Master Code List "Duplicate profile": a copy of a profile on a new code number.
 *
 * Every profile number is a code the client paid for, so the copy is written onto the next
 * unused code on Code Balance (the same slot "Add a New Code" would claim). That code keeps
 * its own number, expiry, purchase and free/renewal flags; everything the client set up on the
 * original — template type, all fields and switches, section order, logos, pictures,
 * documents, videos, web links, contacts, checklist, the Form Builder questions, recipients
 * and form settings — is copied onto it. The Code Profile Name and the Form name start blank.
 *
 * Nothing that records use of the original is copied: scans, visitor details, form
 * submissions, participants and their reminder list, label orders, the QR image and short
 * link (the copy gets its own) and the analytics key.
 *
 * Files are copied, not shared. Deleting a profile unlinks its files on the public disk
 * (CodeReleaseService), so a copy pointing at the original's logo would lose it the day either
 * one is deleted. A name that does not resolve on the public disk (the frozen legacy media
 * tree) is never unlinked by the app, so it is safe to share and is kept as it is.
 */
class ProfileDuplicator
{
    /**
     * profiles columns that describe the code itself or its use, not the profile content.
     * They come from the unused code the copy is written onto (or are rebuilt), never from
     * the original. Everything else on the row is content and is copied.
     *
     * @var list<string>
     */
    private const NOT_COPIED_COLUMNS = [
        'id',
        'client_id',
        'user_id',
        'code_purchase_id',
        'expired_at',
        'payment_status',
        'free_code',
        'renewal_required',
        'is_reseller_code',
        'reseller_client_id',
        'update_or_not',
        'deleted',
        'created_at',
        'updated_at',
        // Rebuilt for the new code number.
        'shorturl',
        'analytic_key',
        'form_id',
    ];

    /** Templates that cannot be copied: a VOCC profile is one person's card with its own login. */
    public const NOT_DUPLICABLE_TYPES = ['voc'];

    public const NO_UNUSED_CODE = 'No unused code is available. Buy codes, then try again.';

    public const EXPIRED = 'You can not perform this action on an expired code profile.';

    public const NOT_DUPLICABLE = 'VOCC profiles cannot be duplicated.';

    /** @var list<string> Paths written to the public disk by the current copy. */
    private array $copiedFiles = [];

    public function __construct(
        private readonly ProfileDraftSlotService $slots,
        private readonly FormLibraryService $formLibrary,
        private readonly FormBuilderService $formBuilder,
        private readonly ProfileQrService $qr,
    ) {}

    public static function canDuplicate(Profile $profile): bool
    {
        return ! in_array($profile->typeSlug(), self::NOT_DUPLICABLE_TYPES, true);
    }

    /**
     * Copy $source onto the client's next unused code. Returns the new profile.
     *
     * @throws RuntimeException with one of the messages above when it cannot be done.
     */
    public function duplicate(Profile $source, ?ClientUser $member = null): Profile
    {
        $source->loadMissing('equipmentType');

        if (! self::canDuplicate($source)) {
            throw new RuntimeException(self::NOT_DUPLICABLE);
        }

        if ($source->isExpired()) {
            throw new RuntimeException(self::EXPIRED);
        }

        $this->copiedFiles = [];

        try {
            $copy = DB::transaction(function () use ($source, $member): Profile {
                $slot = $this->claimUnusedCode((int) $source->client_id);

                if (! $slot) {
                    throw new RuntimeException(self::NO_UNUSED_CODE);
                }

                // Unused codes in the live data sometimes still hold an old profile's rows.
                $slot = $this->slots->resetContentForCreate($slot);
                $this->clearLeftovers((int) $slot->id);

                $this->copyProfileRow($source, $slot, $member);
                $this->copyMedia($source, $slot);
                $this->copyRows($source, $slot);
                $this->copyForm($source, $slot);

                return $slot->fresh(['equipmentType', 'client']) ?? $slot;
            });
        } catch (\Throwable $exception) {
            $this->removeCopiedFiles();

            throw $exception;
        }

        // A sub-user with a restricted list must see the profile they just made.
        $member?->grantProfileVisibility((int) $copy->id);

        // Same as the first Save of a new profile: its own QR image and short link. A failure
        // here is not fatal - the editor and every download regenerate a missing QR on demand.
        $this->qr->ensureFor($copy);

        return $copy->fresh(['equipmentType', 'client']) ?? $copy;
    }

    private function claimUnusedCode(int $clientId): ?Profile
    {
        return Profile::query()
            ->where('client_id', $clientId)
            ->active()
            ->openSlot()
            ->where(function ($query): void {
                $query->whereNull('expired_at')->orWhere('expired_at', '>', now());
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
    }

    /** Rows resetContentForCreate() does not clear, for an unused code that still carries them. */
    private function clearLeftovers(int $profileId): void
    {
        foreach (['qrimage', 'checklist_item'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'profile_id')) {
                DB::table($table)->where('profile_id', $profileId)->delete();
            }
        }
    }

    private function copyProfileRow(Profile $source, Profile $slot, ?ClientUser $member): void
    {
        $fill = [];

        foreach ($source->getAttributes() as $column => $value) {
            if (! in_array($column, self::NOT_COPIED_COLUMNS, true)) {
                $fill[$column] = $value;
            }
        }

        // The requirement: the copy's profile name and form name start blank.
        $fill['code_profile_name'] = '';
        $fill['form_title'] = '';

        // A URL Link profile's name IS its title ("Application"): the model copies it into
        // code_profile_name on every save, so it has to be blank as well.
        if ($source->typeSlug() === 'code') {
            $fill['name'] = '';
        }

        $fill['form_id'] = 0;
        $fill['shorturl'] = '';
        $fill['analytic_key'] = '';

        if ($member) {
            $fill['user_id'] = $member->id;
        }

        // Raw attributes, so the copy stores exactly what the original stores (no cast round
        // trip on the legacy enum('0','1') and zero-date columns).
        $slot->setRawAttributes(array_merge($slot->getAttributes(), $fill));

        // Values this service sets itself go through the casts: on the live enum('0','1')
        // columns a raw PHP true is bound as 1, which MySQL reads as the FIRST enum value '0'
        // - the copy stayed an unused code, missing from the Master Code List.
        $slot->forceFill([
            'update_or_not' => true,
            'deleted' => false,
        ]);

        $slot->save();
    }

    private function copyMedia(Profile $source, Profile $copy): void
    {
        $owner = ['client_id' => $copy->client_id, 'user_id' => $copy->user_id, 'profile_id' => $copy->id];

        // Only the logo in use (legacy kept every old upload as another row).
        if ($logo = $source->logos()->first()) {
            $this->copyRow($logo, Logo::class, $owner, 'logo_name', 'profiles/logos');
        }

        if ($logo = $source->logosExtra()->first()) {
            $this->copyRow($logo, LogoExtra::class, $owner, 'logo_name', 'profiles/logos');
        }

        foreach ($source->pictures()->orderBy('id')->get() as $picture) {
            if (! $this->isTemp($picture)) {
                $this->copyRow($picture, Picture::class, $owner, 'picture_name', 'profiles/pictures');
            }
        }

        foreach ($source->picturesExtra()->orderBy('id')->get() as $picture) {
            if (! $this->isTemp($picture)) {
                $this->copyRow($picture, PictureExtra::class, $owner, 'picture_name', 'profiles/pictures');
            }
        }

        foreach ($source->documents()->get() as $document) {
            if (! $this->isTemp($document)) {
                $this->copyRow($document, Document::class, $owner, 'doc_name', 'profiles/documents');
            }
        }

        foreach ($source->videos()->orderBy('id')->get() as $video) {
            // YouTube ids, no file.
            $this->copyRow($video, Video::class, $owner);
        }
    }

    private function copyRows(Profile $source, Profile $copy): void
    {
        foreach ($source->weblinks()->orderBy('id')->get() as $weblink) {
            $this->copyRow($weblink, Weblink::class, ['profile_id' => $copy->id]);
        }

        foreach ($source->contacts()->orderBy('id')->get() as $contact) {
            $this->copyRow($contact, ProfileContact::class, ['profile_id' => $copy->id, 'datestamp' => now()]);
        }

        // The list itself. datetime is when an item was added, so the copy's items are dated
        // now; visitors' ticks (checklist_item_checked) belong to the original's items and are
        // not copied.
        foreach ($source->checklistItems()->orderBy('id')->get() as $item) {
            $this->copyRow($item, ChecklistItem::class, ['profile_id' => $copy->id, 'datetime' => null]);
        }
    }

    private function copyForm(Profile $source, Profile $copy): void
    {
        $this->formLibrary->copyFromProfile((int) $source->id, $copy);

        $this->keepAppliedSources($source, $copy);

        $copy->refresh();

        $emails = $this->formBuilder->recipientsForProfile($source)
            ->pluck('recipient_email')
            ->map(fn ($email): string => (string) $email)
            ->filter()
            ->values()
            ->all();

        if ($emails !== []) {
            $this->formBuilder->syncRecipients($copy, $emails);
            $copy->refresh();
        }

        // copyFromProfile() switches the form on for the copy; keep the original's switches.
        $copy->forceFill([
            'form_title' => '',
            'form_is_enable' => $source->getRawOriginal('form_is_enable'),
            'form_active' => $source->getRawOriginal('form_active'),
        ]);

        // Cast-aware compare: only write when something differs.
        if ($copy->isDirty()) {
            $copy->save();
        }
    }

    /**
     * copyFromProfile() stamps every cloned question "applied from profile:<id>", which makes
     * the editor show "Use an existing form ✓ Profile #<id>" (and its × removes the questions).
     * A duplicate's form is its own, so each question keeps the marker its original had
     * (usually none). The copy's form is empty before the clone and both lists are read in
     * question order, so they pair one to one.
     */
    private function keepAppliedSources(Profile $source, Profile $copy): void
    {
        if (! Schema::hasColumn('form_builder_question', 'applied_source')) {
            return;
        }

        $sourceMarkers = FormBuilderQuestion::query()
            ->where('profile_id', $source->id)
            ->orderBy('question_order')
            ->pluck('applied_source')
            ->values();

        $copyIds = FormBuilderQuestion::query()
            ->where('profile_id', $copy->id)
            ->orderBy('question_order')
            ->pluck('question_id')
            ->values();

        if ($sourceMarkers->count() !== $copyIds->count()) {
            return;
        }

        foreach ($copyIds as $index => $questionId) {
            $marker = $sourceMarkers[$index];

            FormBuilderQuestion::query()
                ->where('question_id', $questionId)
                ->update(['applied_source' => ($marker === null || $marker === '') ? null : $marker]);
        }
    }

    /**
     * Insert a copy of $row with $overrides, copying the file in $fileColumn when it is one
     * the app owns.
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $modelClass
     * @param  array<string, mixed>  $overrides
     */
    private function copyRow(
        \Illuminate\Database\Eloquent\Model $row,
        string $modelClass,
        array $overrides,
        ?string $fileColumn = null,
        ?string $fallbackDirectory = null,
    ): void {
        $attributes = $row->getAttributes();
        unset($attributes[$row->getKeyName()]);

        foreach ($overrides as $column => $value) {
            if (array_key_exists($column, $attributes) || $column === 'profile_id') {
                $attributes[$column] = $value;
            }
        }

        if ($fileColumn !== null && array_key_exists($fileColumn, $attributes)) {
            $attributes[$fileColumn] = $this->copyFile((string) $attributes[$fileColumn], (string) $fallbackDirectory);
        }

        /** @var \Illuminate\Database\Eloquent\Model $new */
        $new = new $modelClass;

        // Let Eloquent stamp the copy with its own time, through the model's own columns
        // (weblink has created_at only).
        if ($new->usesTimestamps()) {
            foreach ([$new->getCreatedAtColumn(), $new->getUpdatedAtColumn()] as $column) {
                if ($column !== null) {
                    unset($attributes[$column]);
                }
            }
        }

        $new->setRawAttributes($attributes);
        $new->save();
    }

    /**
     * Copy a stored media file and return the name to store on the copy.
     *
     * Files under images/ are the legacy media tree, mounted read-only on the server, so a
     * copy is written to the app's own upload folder for that kind instead.
     */
    private function copyFile(string $storedName, string $fallbackDirectory): string
    {
        $path = PublicMediaPath::normalize($storedName);

        if ($path === '' || str_contains($path, '..')) {
            return $storedName;
        }

        $disk = Storage::disk('public');

        try {
            if (! $disk->exists($path)) {
                // Not an app-owned file (or already missing): the app never deletes it.
                return $storedName;
            }

            $directory = dirname($path);

            if ($directory === '.' || $directory === '' || str_starts_with($path, 'images/')) {
                $directory = $fallbackDirectory;
            }

            $extension = pathinfo($path, PATHINFO_EXTENSION);
            $base = Str::limit(Str::slug(pathinfo($path, PATHINFO_FILENAME)) ?: 'file', 60, '');
            $target = $directory.'/'.$base.'-'.Str::lower(Str::random(10)).($extension !== '' ? '.'.$extension : '');

            if (! $disk->copy($path, $target)) {
                throw new RuntimeException('copy returned false');
            }

            $this->copiedFiles[] = $target;

            return $target;
        } catch (\Throwable $exception) {
            // A file the app owns could not be copied. Sharing it would let a later delete of
            // either profile remove it from both, so stop instead.
            Log::warning('Duplicate profile: could not copy a file', [
                'path' => $path,
                'message' => $exception->getMessage(),
            ]);

            throw new RuntimeException('A file of this profile could not be copied. Nothing was changed; please try again.');
        }
    }

    private function removeCopiedFiles(): void
    {
        foreach ($this->copiedFiles as $path) {
            try {
                Storage::disk('public')->delete($path);
            } catch (\Throwable) {
                // Best effort: an orphan file is harmless.
            }
        }

        $this->copiedFiles = [];
    }

    private function isTemp(\Illuminate\Database\Eloquent\Model $row): bool
    {
        $raw = $row->getAttributes()['is_temp'] ?? 0;

        return in_array((string) $raw, ['1', 'true'], true);
    }
}
