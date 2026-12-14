<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Legacy `checklist_item_checked`: per-visitor-session ticks on scan-page checklists.
 *
 * The live database already has it (same columns), so this only creates it where it is
 * missing - a fresh install or the test schema. No foreign key: the live app user has no
 * REFERENCES privilege and the legacy table never had one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('checklist_item_checked')) {
            return;
        }

        Schema::create('checklist_item_checked', function (Blueprint $table) {
            $table->increments('id');
            $table->string('ip', 255)->default('');
            $table->integer('checklist_item_id')->index();
            $table->dateTime('datetime');
            $table->string('session_id', 100)->default('');
        });
    }

    public function down(): void
    {
        // Never drop: on the live database this table holds legacy data.
    }
};
