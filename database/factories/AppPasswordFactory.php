<?php

namespace Database\Factories;

use App\Models\AppPassword;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AppPassword>
 */
class AppPasswordFactory extends Factory
{
    protected $model = AppPassword::class;

    /**
     * A stored app password whose secret nobody knows. When the secret is
     * needed, use AppPassword::issue() or the withSecret() state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => 'Device '.fake()->unique()->numerify('#####'),
            'token_hash' => hash('sha256', fake()->unique()->uuid()),
            'hint' => fake()->lexify('?????'),
            'last_used_at' => null,
            'last_used_ip' => null,
            'last_used_agent' => null,
        ];
    }

    /**
     * Store the hash of a known secret (25 characters of a-z and 2-7, with
     * or without dashes).
     */
    public function withSecret(string $secret): static
    {
        $canonical = AppPassword::canonical($secret)
            ?? throw new \InvalidArgumentException('Not a valid app password secret.');

        return $this->state(fn () => [
            'token_hash' => hash('sha256', $canonical),
            'hint' => substr($canonical, 0, AppPassword::GROUP),
        ]);
    }

    public function used(?string $ip = '100.64.0.2', ?string $agent = 'Microsoft-WebDAV-MiniRedir/10.0.26100'): static
    {
        return $this->state(fn () => [
            'last_used_at' => now()->subHour(),
            'last_used_ip' => $ip,
            'last_used_agent' => $agent,
        ]);
    }
}
