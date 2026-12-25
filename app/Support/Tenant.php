<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Syarikat semasa. Nilainya disimpan pada sambungan PostgreSQL, dan row-level security menapis setiap query dengannya.
 * Kalau sambungan terputus, nilai itu hilang bersamanya, jadi query tak nampak apa-apa dan bukannya nampak semua.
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
        return self::current() ?? throw new LogicException('Tiada syarikat dipilih.');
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
