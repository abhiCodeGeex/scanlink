<?php

namespace App\Models;

use App\Models\Concerns\FillsLegacyNotNullDefaults;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChecklistItem extends Model
{
    use FillsLegacyNotNullDefaults;

    protected $table = 'checklist_item';

    /** Live `checklist_item` table has no timestamp columns. */
    public $timestamps = false;

    protected $fillable = ['profile_id', 'checklist_item', 'datetime'];

    /**
     * @return array<string, mixed>
     */
    protected static function legacyNotNullDefaults(): array
    {
        return [
            'checklist_item' => '',
            // When the item was added (legacy meaning). It is NOT the ticked state: ticks are
            // per visitor session in checklist_item_checked (ChecklistItemChecked).
            'datetime' => now()->format('Y-m-d H:i:s'),
        ];
    }

    protected function casts(): array
    {
        return ['datetime' => 'datetime'];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }
}
