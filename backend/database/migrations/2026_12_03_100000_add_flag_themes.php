<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Three themes join console and listing: tricolore (France), tekhelet (Israel) and reggae. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT users_theme_check');
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_theme_check CHECK (theme IN ('console', 'listing', 'tricolore', 'tekhelet', 'reggae'))");
    }

    public function down(): void
    {
        DB::statement("UPDATE users SET theme = 'console' WHERE theme NOT IN ('console', 'listing')");
        DB::statement('ALTER TABLE users DROP CONSTRAINT users_theme_check');
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_theme_check CHECK (theme IN ('console', 'listing'))");
    }
};
