<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A confirmation of one change to a person's second factors. The session holds only the token;
 * the row decides, so clearing a cache or copying a session can neither revive nor reuse it.
 *
 * @property string $id
 * @property int $user_id
 */
final class FactorConfirmation extends Model
{
    // model:prune deletes expired rows in batches of --chunk (default 1000) and has --pretend.
    use MassPrunable;

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /** @return string the token to keep in the session */
    public static function issue(User $user, string $action, string $factors, ?string $binding, int $seconds): string
    {
        $token = Str::random(48);
        self::query()->create([
            'id' => hash('sha256', $token),
            'user_id' => $user->id,
            'action' => $action,
            'factors' => $factors,
            'binding' => $binding,
            'expires_at' => now()->addSeconds($seconds),
        ]);

        return $token;
    }

    /**
     * Whether the token is live and matches. With $shouldConsume it must also be unspent, and one
     * conditional update spends it, so exactly one of several concurrent requests wins. Without,
     * a spent token still answers until it expires. A null action matches any.
     */
    public static function claim(mixed $token, User $user, ?string $action, string $factors, ?string $binding, bool $shouldConsume): bool
    {
        if (! is_string($token) || $token === '') {
            return false;
        }

        $query = self::query()
            ->whereKey(hash('sha256', $token))
            ->where('user_id', $user->id)
            ->where('factors', $factors)
            ->when($shouldConsume, fn ($rows) => $rows->whereNull('consumed_at'))
            ->where('expires_at', '>', now())
            ->when($action !== null, fn ($rows) => $rows->where('action', $action))
            ->when($binding !== null, fn ($rows) => $rows->where('binding', $binding), fn ($rows) => $rows->whereNull('binding'));

        return $shouldConsume ? $query->update(['consumed_at' => now()]) === 1 : $query->exists();
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return self::query()->where('expires_at', '<=', now());
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'consumed_at' => 'datetime'];
    }
}
