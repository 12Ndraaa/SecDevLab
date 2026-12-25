<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Lab;
use App\Models\LabSession;
use App\Models\User;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Data that every visitor sees, kept on the local disk because the database can be a slow round trip away.
 * shortcut: a model event clears only this container's copy, use a shared store such as Redis with more than one replica.
 */
class SharedPageCache
{
    private const CATALOG = 'shared:catalog';

    private const SOLVES = 'shared:solves';

    public static function store(): Repository
    {
        return Cache::store(config('cache.local'));
    }

    /**
     * Categories with their labs, without the large lab columns that only the lab page needs.
     *
     * @return Collection<int, Category>
     */
    public static function catalog(): Collection
    {
        return self::store()->remember(self::CATALOG, 300, static fn (): Collection => Category::with(
            'labs:id,category_id,title,href,difficulty,difficulty_class,description_html,sort_order'
        )->orderBy('sort_order')->get());
    }

    /**
     * @return array{users: Collection<int, User>, solves: Collection<int, LabSession>}
     */
    public static function solves(): array
    {
        return self::store()->remember(self::SOLVES, 60, static fn (): array => [
            'users' => User::all(['id', 'name', 'role', 'created_at']),
            'solves' => LabSession::with('lab:id,category_id,difficulty')
                ->where('solved', true)
                ->get(['id', 'user_id', 'lab_id', 'solved_at']),
        ]);
    }

    public static function forgetSolves(): void
    {
        self::store()->forget(self::SOLVES);
    }

    public static function forgetCatalog(): void
    {
        self::store()->forget(self::CATALOG);
        self::forgetSolves();
    }

    public static function registerInvalidation(): void
    {
        foreach ([Category::class, Lab::class] as $model) {
            $model::saved(static fn () => self::forgetCatalog());
            $model::deleted(static fn () => self::forgetCatalog());
        }

        User::saved(static fn () => self::forgetSolves());
        User::deleted(static fn () => self::forgetSolves());

        // Labs save their session on every click, so only a new solve counts.
        LabSession::saved(static function (LabSession $session): void {
            if ($session->solved && ($session->wasRecentlyCreated || $session->wasChanged('solved'))) {
                self::forgetSolves();
            }
        });
        LabSession::deleted(static fn () => self::forgetSolves());
    }
}
