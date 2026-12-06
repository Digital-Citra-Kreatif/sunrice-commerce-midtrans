<?php

declare(strict_types=1);

namespace Sunrice\CommerceMidtrans;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Failover: after `threshold` failed payment pages within `window`
 * seconds, the method counts as down for `cooldown` seconds and checkout
 * stops offering it, so shoppers see the next method in the store's
 * payment order (Settings → Store → Payments), e.g. Xendit. A page that
 * opens again ends the outage at once. Config commerce-midtrans.failover;
 * a threshold of 0 switches it off.
 */
class Outage
{
    public function __construct(protected string $name = 'midtrans') {}

    public function down(): bool
    {
        return $this->threshold() > 0 && $this->until() !== null;
    }

    /** When the method is offered again (null: it is). */
    public function until(): ?CarbonInterface
    {
        $until = Cache::get($this->key('until'));

        return is_int($until) && $until > now()->getTimestamp() ? Carbon::createFromTimestamp($until) : null;
    }

    /** A failed call; returns true when this one took the method down. */
    public function failed(): bool
    {
        $threshold = $this->threshold();
        if ($threshold <= 0) {
            return false;
        }
        $config = (array) config("commerce-{$this->name}.failover", []);
        Cache::add($this->key('failures'), 0, (int) ($config['window'] ?? 300));
        $failures = (int) Cache::increment($this->key('failures'));
        if ($failures < $threshold || $this->until() !== null) {
            return false;
        }
        Cache::put($this->key('until'), now()->addSeconds((int) ($config['cooldown'] ?? 300))->getTimestamp(), (int) ($config['cooldown'] ?? 300));
        logger()->warning("Commerce {$this->name}: payment pages failed {$failures} times in a row; checkout offers the other payment methods for now.");

        return true;
    }

    public function recovered(): void
    {
        Cache::forget($this->key('failures'));
        Cache::forget($this->key('until'));
    }

    protected function threshold(): int
    {
        return (int) (config("commerce-{$this->name}.failover.threshold") ?? 3);
    }

    protected function key(string $what): string
    {
        return "commerce-{$this->name}:outage:{$what}";
    }
}
