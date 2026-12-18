<?php

namespace App\Services\Duplicates;

use Illuminate\Support\Facades\DB;

/**
 * Groups of different shots the owner decided to keep as they are
 * (table duplicate_dismissals). A group is known by the MD5 of its sorted
 * file ids: when a shot joins or leaves it, it is a new group and shows
 * up again. Only for tiers of different pictures (SimilarFinder::SHOT_TIERS):
 * copies of one picture are always worth showing.
 */
class Dismissals
{
    /** @param  list<string>  $ids */
    public static function signature(array $ids): string
    {
        $ids = array_map(fn (string $id): string => strtolower($id), $ids);
        sort($ids);

        return md5(implode(',', $ids));
    }

    /**
     * Signatures the user dismissed in a tier.
     *
     * @return array<string, true>
     */
    public function signatures(int $userId, string $tier): array
    {
        return DB::table('duplicate_dismissals')
            ->where('user_id', $userId)
            ->where('tier', $tier)
            ->pluck('signature')
            ->mapWithKeys(fn ($signature) => [(string) $signature => true])
            ->all();
    }

    /** @param  list<string>  $ids */
    public function dismiss(int $userId, string $tier, array $ids): void
    {
        DB::table('duplicate_dismissals')->insertOrIgnore([
            'user_id' => $userId,
            'tier' => $tier,
            'signature' => self::signature($ids),
            'created_at' => now(),
        ]);
    }

    public function forget(int $userId, string $tier, string $signature): void
    {
        DB::table('duplicate_dismissals')
            ->where('user_id', $userId)
            ->where('tier', $tier)
            ->where('signature', $signature)
            ->delete();
    }
}
