<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The tabs at the bottom of a phone or tablet screen (Phase 17, docs/pwa.md): a person may choose up to four screens of their own menu.
 * Null means "the standard tabs for what I may open" (NavigationMenu::tabs). Only menu keys are stored — never a URL — and each is checked
 * against the person's menu again whenever the tabs are drawn, so a right taken away removes its tab.
 *
 * Rollback: dropping the column loses only the choices; everyone is back on the standard tabs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('app_tabs')->nullable()->after('default_company_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('app_tabs');
        });
    }
};
