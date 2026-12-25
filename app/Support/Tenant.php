<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The current company. It is kept on the PostgreSQL connection, and row-level security filters every query by it.
 * If the connection drops, the value goes with it, so queries see nothing rather than everything.
 */
final class Tenant
{
    private const KEY = 'tenant.company';

    public static function current(): ?int
    {
        return app()->bound(self::KEY) ? app(self::KEY) : null;
    }

    public static function id(): int
    {
        return self::current() ?? throw new LogicException('No company chosen.');
    }

    public static function use(?int $companyId): void
    {
        DB::select("SELECT set_config('app.company_id', ?, false)", [(string) $companyId]);
        app()->instance(self::KEY, $companyId);
    }

    /** @template T @param callable(): T $work @return T */
    public static function run(int $companyId, callable $work): mixed
    {
        $before = self::current();
        self::use($companyId);
        try {
            return $work();
        } finally {
            self::use($before);
        }
    }
}
