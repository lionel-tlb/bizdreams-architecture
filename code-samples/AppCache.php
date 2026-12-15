<?php

namespace App\Support\Cache;

use DateTimeInterface;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AppCache
{
    private const TAG_INDEX_TTL_SECONDS = 86400;

    /**
     * Determine whether the current HTTP request explicitly requests bypassing cache.
     */
    public static function isForceFresh(): bool
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return false;
        }

        $request = request();

        return $request->header('X-Force-Fresh') === '1'
            || $request->boolean('fresh');
    }

    /**
     * Remember a value under one or more tags, seamlessly supporting both tagged stores
     * (Redis, Array) and untagged stores (Database, File).
     *
     * @param  array<int, string>  $tags
     */
    public static function rememberWithTags(
        array $tags,
        string $key,
        DateTimeInterface|int $ttl,
        callable $callback
    ): mixed {
        if (static::isForceFresh()) {
            $epochsBefore = static::readTagEpochs($tags);
            $freshValue = $callback();
            if ($epochsBefore === static::readTagEpochs($tags)) {
                static::putWithTags($tags, $key, $freshValue, $ttl);
            }

            return $freshValue;
        }

        if (Cache::supportsTags()) {
            $cached = Cache::tags($tags)->get($key);
            if ($cached !== null) {
                return $cached;
            }

            $epochsBefore = static::readTagEpochs($tags);
            $value = $callback();
            if ($epochsBefore === static::readTagEpochs($tags)) {
                Cache::tags($tags)->put($key, $value, $ttl);
            }

            return $value;
        }

        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached;
        }

        $epochsBefore = static::readTagEpochs($tags);
        $value = $callback();
        if ($epochsBefore === static::readTagEpochs($tags)) {
            static::putWithTags($tags, $key, $value, $ttl);
        }

        return $value;
    }

    /**
     * Store a value under one or more tags.
     *
     * @param  array<int, string>  $tags
     */
    public static function putWithTags(
        array $tags,
        string $key,
        mixed $value,
        DateTimeInterface|int $ttl
    ): void {
        if (Cache::supportsTags()) {
            Cache::tags($tags)->put($key, $value, $ttl);

            return;
        }

        Cache::put($key, $value, $ttl);

        foreach ($tags as $tag) {
            static::withTagIndexLock($tag, static function () use ($tag, $key): void {
                $indexKey = static::tagIndexKey($tag);
                $keys = Cache::get($indexKey, []);
                if (! is_array($keys)) {
                    $keys = [];
                }

                if (! in_array($key, $keys, true)) {
                    $keys[] = $key;
                    Cache::put($indexKey, $keys, self::TAG_INDEX_TTL_SECONDS);
                }
            });
        }
    }

    /**
     * Flush all cached entries associated with any of the given tags.
     *
     * @param  array<int, string>|string  $tags
     */
    public static function flushTags(array|string $tags): void
    {
        $tagList = array_values(array_unique((array) $tags));
        if (empty($tagList)) {
            return;
        }

        static::bumpTagEpochs($tagList);

        if (Cache::supportsTags()) {
            Cache::tags($tagList)->flush();

            return;
        }

        foreach ($tagList as $tag) {
            static::withTagIndexLock($tag, static function () use ($tag): void {
                $indexKey = static::tagIndexKey($tag);
                $keys = Cache::get($indexKey, []);
                if (is_array($keys)) {
                    foreach ($keys as $cachedKey) {
                        Cache::forget($cachedKey);
                    }
                }
                Cache::forget($indexKey);
            });
        }
    }

    /**
     * Flush the given tags only after the surrounding database transaction commits.
     *
     * @param  array<int, string>|string  $tags
     */
    public static function flushAfterCommit(array|string $tags): void
    {
        $tagList = array_values(array_unique((array) $tags));
        if (empty($tagList)) {
            return;
        }

        DB::afterCommit(static function () use ($tagList): void {
            static::flushTags($tagList);
        });
    }

    public static function vitrineTag(string $companyId): string
    {
        return "company:{$companyId}:vitrine";
    }

    public static function vitrineKey(string $companyId, string $items, ?string $viewerKey = null): string
    {
        return $viewerKey
            ? "company:{$companyId}:vitrine:{$items}:{$viewerKey}"
            : "company:{$companyId}:vitrine:{$items}";
    }

    public static function statsTag(string $companyId): string
    {
        return "company:{$companyId}:stats";
    }

    public static function overviewMetricsKey(string $companyId): string
    {
        return "company:{$companyId}:overview:metrics";
    }

    public static function overviewAnalyticsKey(string $companyId): string
    {
        return "company:{$companyId}:overview:analytics";
    }

    public static function entrepriseStatsKey(string $companyId): string
    {
        return "company:{$companyId}:entreprise:stats";
    }

    public static function teamsTag(string $companyId): string
    {
        return "company:{$companyId}:teams";
    }

    public static function projectsTag(string $companyId): string
    {
        return "company:{$companyId}:projects";
    }

    public static function userChatsTag(string $userClass, string $userId): string
    {
        return "user:{$userClass}:{$userId}:chats";
    }

    public static function userChatsKey(string $userClass, string $userId): string
    {
        return "chats:list:{$userClass}:{$userId}";
    }

    public static function chatMessagesTag(string $chatId): string
    {
        return "chat:{$chatId}:messages";
    }

    public static function chatMessagesPageOneKey(string $chatId): string
    {
        return "chat:{$chatId}:messages:p1";
    }

    public static function favoritesTag(string $customerId): string
    {
        return "user:customer:{$customerId}:favorites";
    }

    public static function userNotificationsTag(string $userClass, string $userId): string
    {
        return "user:{$userClass}:{$userId}:notifications";
    }

    public static function userUnreadNotificationsKey(string $userClass, string $userId): string
    {
        return "notifications:unread_count:{$userClass}:{$userId}";
    }

    private static function tagIndexKey(string $tag): string
    {
        return "tag_index:{$tag}";
    }

    /**
     * Execute a tag index mutation under an atomic lock when the active cache store supports locks.
     */
    private static function withTagIndexLock(string $tag, callable $callback): mixed
    {
        if (Cache::getStore() instanceof LockProvider) {
            return Cache::lock("lock:tag_index:{$tag}", 5)->block(5, $callback);
        }

        return $callback();
    }

    /**
     * Read current generation epochs for the given tags to detect concurrent invalidations.
     *
     * @param  array<int, string>  $tags
     * @return array<string, int>
     */
    private static function readTagEpochs(array $tags): array
    {
        $epochs = [];
        foreach ($tags as $tag) {
            $epochs[$tag] = (int) Cache::get(static::tagEpochKey($tag), 0);
        }

        return $epochs;
    }

    /**
     * Bump generation epochs for the given tags so in-flight cache-aside misses skip stale write-back.
     *
     * @param  array<int, string>  $tags
     */
    private static function bumpTagEpochs(array $tags): void
    {
        foreach ($tags as $tag) {
            static::withTagIndexLock("epoch:{$tag}", static function () use ($tag): void {
                $epochKey = static::tagEpochKey($tag);
                $next = ((int) Cache::get($epochKey, 0)) + 1;
                Cache::put($epochKey, $next, self::TAG_INDEX_TTL_SECONDS);
            });
        }
    }

    private static function tagEpochKey(string $tag): string
    {
        return "tag_epoch:{$tag}";
    }
}
