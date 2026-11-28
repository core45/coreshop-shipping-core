<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Binds a shipping row to a package handler (e.g. 'inpost_locker'); null means an ordinary
 * method. Guarded both ways so re-runs, and shops that already have the column, are safe;
 * an existing column without an index gets the index.
 *
 * No backfill on purpose: id 1 is not the locker row in every shop. Each shop binds its
 * rows explicitly during adoption.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('shippings', 'handler')) {
            if (!Schema::hasIndex('shippings', ['handler'])) {
                Schema::table('shippings', function (Blueprint $table): void {
                    $table->index('handler');
                });
            }

            return;
        }

        Schema::table('shippings', function (Blueprint $table): void {
            $table->string('handler', 50)->nullable()->index();
        });
    }

    /**
     * Rollback always drops the column, including on a shop that had it before this package
     * was installed: the migration cannot tell who created it.
     */
    public function down(): void
    {
        if (!Schema::hasColumn('shippings', 'handler')) {
            return;
        }

        // The index goes first: SQLite refuses to drop a column that is still indexed.
        if (Schema::hasIndex('shippings', ['handler'])) {
            Schema::table('shippings', function (Blueprint $table): void {
                $table->dropIndex(['handler']);
            });
        }

        Schema::table('shippings', function (Blueprint $table): void {
            $table->dropColumn('handler');
        });
    }
};
