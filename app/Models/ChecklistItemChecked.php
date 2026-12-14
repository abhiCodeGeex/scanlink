<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One visitor's tick on a scan-page checklist item (legacy `checklist_item_checked`).
 *
 * Legacy kept ticks per browser session (Model_Checklistitem::checklistItemCheck), so each
 * person scanning the code works through their own list; `checklist_item.datetime` is only
 * the date the item was added, never its ticked state.
 */
class ChecklistItemChecked extends Model
{
    protected $table = 'checklist_item_checked';

    /** Live table has its own `datetime` column, no Laravel timestamps. */
    public $timestamps = false;

    protected $fillable = ['checklist_item_id', 'ip', 'datetime', 'session_id'];

    protected function casts(): array
    {
        return ['datetime' => 'datetime'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(ChecklistItem::class, 'checklist_item_id');
    }

    /**
     * Ids of $profileId's checklist items ticked in this browser session.
     *
     * @return list<int>
     */
    public static function idsCheckedInSession(int $profileId, string $sessionId): array
    {
        if ($sessionId === '') {
            return [];
        }

        return static::query()
            ->where('session_id', $sessionId)
            ->whereHas('item', fn (Builder $query) => $query->where('profile_id', $profileId))
            ->pluck('checklist_item_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
