<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where a conversion's click id (gclid) came from and how the pre-send check went.
 * See docs/modules/integrations.md, section "Звірка gclid перед відправкою".
 *
 * click_source:
 *   lead        - gclid was already in the lead when the row was planned
 *   lead_late   - gclid appeared in the lead AFTER the first send (re-sent by conversions:backfill-gclid)
 *   client_lead - gclid taken from another lead of the same client (sales only)
 *   binotel     - gclid found in Binotel call tracking and written into the lead
 *   hash_only   - no gclid anywhere; sent with hashed phone/email only
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversion_outbox', function (Blueprint $table) {
            $table->string('click_source', 20)->nullable()->after('click_id')->index();
            $table->timestamp('gclid_checked_at')->nullable()->after('send_after');
            $table->unsignedSmallInteger('gclid_check_attempts')->default(0)->after('gclid_checked_at');
            $table->timestamp('gclid_deadline_at')->nullable()->after('gclid_check_attempts');
            $table->string('gclid_note', 255)->nullable()->after('gclid_deadline_at');
            $table->string('resend_reason', 40)->nullable()->after('gclid_note');
            $table->timestamp('resent_at')->nullable()->after('resend_reason');
        });

        // History: rows already processed before this change.
        DB::table('conversion_outbox')
            ->whereNotNull('click_id')->where('click_id', '!=', '')
            ->update(['click_source' => 'lead']);

        DB::table('conversion_outbox')
            ->where(fn ($q) => $q->whereNull('click_id')->orWhere('click_id', ''))
            ->whereIn('status', ['sent', 'confirmed'])
            ->update(['click_source' => 'hash_only']);
    }

    public function down(): void
    {
        Schema::table('conversion_outbox', function (Blueprint $table) {
            $table->dropIndex(['click_source']);
            $table->dropColumn([
                'click_source', 'gclid_checked_at', 'gclid_check_attempts', 'gclid_deadline_at',
                'gclid_note', 'resend_reason', 'resent_at',
            ]);
        });
    }
};
