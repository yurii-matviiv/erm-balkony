<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Звіт «фіксація рекламних дзвінків» (call_gclid_share) — аналітичний, не для керівників (рішення власника 15.12.2026).
 * Одержувач: лише користувачі з роллю super_admin (зараз Yurii) напряму, без посади «Керівник компанії».
 */
return new class extends Migration
{
    public function up(): void
    {
        $reportId = DB::table('telegram_reports')->where('type', 'call_gclid_share')->value('id');
        if (! $reportId) {
            return;
        }

        DB::table('position_telegram_report')->where('telegram_report_id', $reportId)->delete();

        $userIds = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('roles.name', 'super_admin')
            ->where('model_has_roles.model_type', 'App\\Models\\User')
            ->pluck('model_has_roles.model_id');

        foreach ($userIds as $userId) {
            DB::table('telegram_report_user')->updateOrInsert(['telegram_report_id' => $reportId, 'user_id' => $userId]);
        }
    }

    public function down(): void
    {
        $reportId = DB::table('telegram_reports')->where('type', 'call_gclid_share')->value('id');
        $positionId = DB::table('positions')->where('key', 'company_head')->value('id');
        if ($reportId && $positionId) {
            DB::table('telegram_report_user')->where('telegram_report_id', $reportId)->delete();
            DB::table('position_telegram_report')->insertOrIgnore(['telegram_report_id' => $reportId, 'position_id' => $positionId]);
        }
    }
};
