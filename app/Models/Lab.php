<?php

namespace App\Models;

use App\Services\CatalogLocalization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Lab extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'category_id',
        'title',
        'href',
        'difficulty',
        'difficulty_class',
        'description_html',
        'sections',
        'profile',
        'sort_order',
    ];

    public function localizedTitle(?string $locale = null): string
    {
        return CatalogLocalization::labTitle(
            (string) $this->id,
            (string) $this->category_id,
            (string) $this->title,
            $locale
        );
    }

    public function localizedDescriptionHtml(?string $locale = null): string
    {
        return CatalogLocalization::labDescriptionHtml(
            (string) $this->id,
            (string) $this->category_id,
            (string) ($this->description_html ?? ''),
            $locale
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function localizedSections(?string $locale = null): array
    {
        $sections = is_array($this->sections) ? $this->sections : [];

        return CatalogLocalization::labSections(
            (string) $this->id,
            (string) $this->category_id,
            $sections,
            $locale
        );
    }

    protected function casts(): array
    {
        return [
            'sections' => 'array',
            'profile' => 'array',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id', 'id');
    }

    public function labSessions(): HasMany
    {
        return $this->hasMany(LabSession::class, 'lab_id', 'id');
    }

    public function difficultyLabel(): string
    {
        return mb_strtoupper(__('academy.difficulty.'.$this->difficulty));
    }

    public function levelDisplayClass(): string
    {
        return match ($this->difficulty) {
            'PRACTITIONER' => 'lab-level-display__practitioner',
            'EXPERT' => 'lab-level-display__expert',
            default => 'lab-level-display__apprentice',
        };
    }

    public static function difficultyClassFor(string $difficulty): string
    {
        return match (strtoupper($difficulty)) {
            'PRACTITIONER' => 'label-light-blue-small',
            'EXPERT' => 'label-purple-small',
            default => 'label-light-green-small',
        };
    }

    public function nextInCategory(): ?self
    {
        return self::where('category_id', $this->category_id)
            ->where('sort_order', '>', (int) $this->sort_order)
            ->orderBy('sort_order')
            ->first();
    }
}
