<?php
// LEGACY-CLEANUP (файл): потрібен лише для синхронізації зі старою CRM. Видалити після повного переходу на нову базу (див. docs/LEGACY-CLEANUP.md).

namespace App\Services\Sync\Mappers;

use App\Models\User;
use App\Services\Sync\AbstractSyncMapper;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Syncs `users` (old CRM) -> `users` (new system).
 *
 * Scope of this version:
 * - Profile data is copied (name/surname/patronymic/email/phone).
 * - The old role (table `atom_roles`) IS synced too — see LEGACY_ROLE_MAP
 *   below — but this is safe by design: every role created here starts
 *   with ZERO permissions. Having a role only makes someone show up
 *   correctly labelled in the UI; it does NOT grant any access to the
 *   admin panel or any data on its own. Real access still has to be
 *   granted by hand, by attaching permissions to a role (or to the user)
 *   from the Roles page — see UserResource / Shield.
 * - The `super_admin` role (the one real admin accounts use) is NEVER
 *   touched by this map, on purpose.
 * - The old password hash IS copied when it is bcrypt (starts with "$2").
 *   Verified against the old CRM source (dev.ERM-btv, AccountController /
 *   User model): it uses password_hash(..., PASSWORD_DEFAULT) and
 *   password_verify() — the exact same bcrypt Laravel uses, so every user
 *   keeps the password they already know. Rows with a non-bcrypt/empty
 *   hash get a random, unusable password instead.
 * - `password` is deliberately EXCLUDED from the on-duplicate update list
 *   (see persistRow() below): it is written once, when the user row is
 *   first created. Without this, every sync run (including the every-
 *   minute scheduled one) would overwrite passwords users have since
 *   changed in the new system — that bug bit us on the first deploy.
 * - The old system stores surname ("last_name") and patronymic
 *   ("middle_name") separately, but most rows have them empty/incorrect.
 *   We copy them as-is; any cleanup happens later, directly on this table.
 */
class UsersSyncMapper extends AbstractSyncMapper
{
    /**
     * old `atom_roles`.id => new role name (Ukrainian, shown in the UI).
     * Taken directly from the `description` column of `atom_roles` in the
     * old database, so nothing is invented here.
     *
     * @var array<int, string>
     */
    private const LEGACY_ROLE_MAP = [
        1 => 'Юзер',
        2 => 'Менеджер',
        3 => 'Адмін',
        4 => 'Розробник',
        5 => 'Установщик',
        6 => 'Рекламний агент',
        7 => 'Фінансист',
        8 => 'Стажер з продажу',
        9 => 'Помічник з найму',
        10 => 'Гугл-асистент',
        11 => 'Керівник відділу продажу',
        12 => 'Керівник компанії',
    ];

    public function key(): string
    {
        return 'users';
    }

    public function label(): string
    {
        return 'Користувачі';
    }

    public function oldTable(): string
    {
        return 'users';
    }

    public function newTable(): string
    {
        return 'users';
    }

    public function fieldMap(): array
    {
        return [
            ['old' => 'id', 'new' => 'legacy_id', 'note' => 'технічне поле, для повторної синхронізації без дублів'],
            ['old' => 'name', 'new' => 'name', 'note' => 'копіюється як є'],
            ['old' => 'last_name', 'new' => 'last_name', 'note' => 'прізвище, копіюється як є (не завжди заповнено)'],
            ['old' => 'middle_name', 'new' => 'middle_name', 'note' => 'по батькові, копіюється як є (не завжди заповнено)'],
            ['old' => 'email', 'new' => 'email', 'note' => 'якщо порожній — генерується тимчасовий, унікальний'],
            ['old' => 'phone', 'new' => 'phone', 'note' => 'приводиться до 380XXXXXXXXX (Phone::normalize)'],
            ['old' => 'additional_phone_number', 'new' => 'additional_phone', 'note' => 'додатковий телефон (картка монтажника)'],
            ['old' => 'viber_is', 'new' => 'viber_is', 'note' => 'є Viber (так/ні)'],
            ['old' => 'district_kyiv', 'new' => 'district_kyiv', 'note' => 'район Києва; «не вказано» → порожньо'],
            ['old' => 'registration_address / residence_address', 'new' => 'registration_address / residence_address', 'note' => 'адреса реєстрації / проживання, як є'],
            ['old' => 'user_percent', 'new' => 'user_percent', 'note' => 'відсоток користувача, як є'],
            ['old' => 'comment', 'new' => 'comment', 'note' => 'коментар до співробітника, як є'],
            ['old' => 'is_active', 'new' => 'is_active', 'note' => 'активний/деактивований співробітник — копіюється як є'],
            ['old' => 'created_at', 'new' => 'created_at', 'note' => 'дата створення зберігається оригінальна'],
            ['old' => 'password', 'new' => 'password', 'note' => 'bcrypt-хеш копіюється (стара CRM використовує той самий алгоритм) — користувач входить зі своїм звичним паролем; записується лише при першому створенні, повторний синк пароль не чіпає'],
            ['old' => 'role_id', 'new' => 'роль (Spatie)', 'note' => 'роль призначається, але без жодних прав доступу — її потрібно налаштувати вручну на сторінці "Ролі"'],
        ];
    }

    /**
     * Same upsert as AbstractSyncMapper::persistRow(), except `password`
     * is NOT in the on-duplicate update list: it is set on first INSERT
     * only. Passwords changed later in the new system (by the user or an
     * admin) must survive every subsequent sync run.
     */
    protected function persistRow(array $newData, array $oldRow, bool $existed): ?int
    {
        \Illuminate\Support\Facades\DB::table($this->newTable())->upsert(
            [$newData],
            ['legacy_id'],
            array_values(array_diff(array_keys($newData), ['password'])),
        );

        return \Illuminate\Support\Facades\DB::table($this->newTable())
            ->where('legacy_id', $newData['legacy_id'])
            ->value('id');
    }

    protected function transformRow(array $oldRow): array
    {
        $email = trim((string) ($oldRow['email'] ?? ''));

        // The new `users` table requires a non-empty, unique email. Old rows
        // sometimes have none (or a blank string) — give them a clearly
        // marked placeholder instead of failing the whole row.
        if ($email === '') {
            $email = 'legacy-user-'.$oldRow['id'].'@imported.local';
        }

        return [
            'name' => (string) ($oldRow['name'] ?? ''),
            'last_name' => $oldRow['last_name'] ?? null,
            'middle_name' => $oldRow['middle_name'] ?? null,
            'email' => $email,
            'phone' => \App\Support\Phone::normalize($oldRow['phone'] ?? null),
            'additional_phone' => ! empty($oldRow['additional_phone_number']) ? \App\Support\Phone::normalize($oldRow['additional_phone_number']) : null,
            'viber_is' => (bool) ($oldRow['viber_is'] ?? false),
            'district_kyiv' => ! empty($oldRow['district_kyiv']) && $oldRow['district_kyiv'] !== 'не вказано' ? $oldRow['district_kyiv'] : null,
            'registration_address' => ! empty($oldRow['registration_address']) ? $oldRow['registration_address'] : null,
            'residence_address' => ! empty($oldRow['residence_address']) ? $oldRow['residence_address'] : null,
            'user_percent' => isset($oldRow['user_percent']) && $oldRow['user_percent'] !== '' ? (int) $oldRow['user_percent'] : null,
            'comment' => ! empty($oldRow['comment']) ? $oldRow['comment'] : null,
            // Old CRM's active/deactivated employee flag — copied as-is
            // so selects like "Хто вніс" can hide former employees.
            'is_active' => (bool) ($oldRow['is_active'] ?? true),
            // Old CRM hashes are bcrypt (password_hash + PASSWORD_DEFAULT,
            // see class docblock) — copy them so people keep the password
            // they already use. Anything else (empty/legacy plaintext)
            // gets a random, unusable password until an admin sets one.
            'password' => str_starts_with((string) ($oldRow['password'] ?? ''), '$2')
                ? (string) $oldRow['password']
                : Hash::make(Str::random(40)),
            'created_at' => $oldRow['created_at'] ?? now(),
            'updated_at' => now(),
        ];
    }

    /**
     * Gives the synced user the role that matches their old role_id.
     * The role is created on first use (with zero permissions) if it
     * doesn't exist yet — see the class docblock for why that is safe.
     *
     * Uses syncRoles() (not addRole()) so that re-running the sync after
     * someone's role changed in the old system updates it here too,
     * instead of leaving them with both the old and new role.
     */
    protected function afterUpsert(array $oldRow, int $newId): void
    {
        $legacyRoleId = (int) ($oldRow['role_id'] ?? 0);
        $roleName = self::LEGACY_ROLE_MAP[$legacyRoleId] ?? null;

        if ($roleName === null) {
            return;
        }

        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);

        $user = User::find($newId);
        $user?->syncRoles([$role]);
    }
}
