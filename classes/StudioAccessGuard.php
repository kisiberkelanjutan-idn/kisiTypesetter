<?php
/**
 * @file plugins/generic/kisiTypesetter/classes/StudioAccessGuard.php
 *
 * Authorization & direct-login helper for Kisi Berkelanjutan Typesetter Studio (OJS 3.5).
 * Allows Site Admin, Journal Manager, Section/Sub Editor, Production Editor, and Layout Editor.
 */

namespace APP\plugins\generic\kisiTypesetter\classes;

class StudioAccessGuard
{
    public const FALLBACK_ROLE_SITE_ADMIN = 1;
    public const FALLBACK_ROLE_MANAGER = 16;
    public const FALLBACK_ROLE_SUB_EDITOR = 17;
    public const FALLBACK_ROLE_ASSISTANT = 4097;
    public const FALLBACK_CONTEXT_NONE = 0;

    /**
     * Resolve OJS Role constant safely (supports standalone CLI unit tests without PKP bootstrap).
     */
    protected static function roleId(string $name, int $fallback): int
    {
        $const = '\PKP\security\Role::' . $name;
        return defined($const) ? (int) constant($const) : $fallback;
    }

    protected static function contextIdNone(): int
    {
        return defined('\PKP\core\PKPApplication::CONTEXT_ID_NONE')
            ? (int) constant('\PKP\core\PKPApplication::CONTEXT_ID_NONE')
            : self::FALLBACK_CONTEXT_NONE;
    }

    /**
     * Check whether a UserGroup localized name or abbreviation belongs to a
     * Layout Editor or Production Editor role (English & Indonesian OJS defaults + common variants).
     */
    public static function isLayoutOrProductionGroupLabel(string $name, string $abbrev = ''): bool
    {
        $normName = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($normName !== '') {
            if (preg_match(
                '/\b(?:layout\s*editors?|production\s*editors?|typesetters?|typesetting|editorial\s+production|production\s+assistants?|layout\s+specialists?)\b/iu',
                $normName
            ) === 1) {
                return true;
            }
            if (preg_match(
                '/\b(?:editor\s+tata\s+letak|penata\s+letak|tata\s+letak|editor\s+produksi|asisten\s+produksi|staf\s+produksi|petugas\s+tata\s+letak)\b/iu',
                $normName
            ) === 1) {
                return true;
            }
        }

        $normAbbrev = strtoupper(trim($abbrev));
        if ($normAbbrev !== '' && in_array($normAbbrev, ['LE', 'PE', 'ETL', 'EP'], true)) {
            return true;
        }

        return false;
    }

    /**
     * Check whether the user holds Site Admin, Journal Manager, or Section/Sub Editor role.
     */
    public static function userHasEditorialManagerRole($user, int $contextId): bool
    {
        if (!$user || !is_object($user) || !method_exists($user, 'hasRole')) {
            return false;
        }

        $siteAdmin = self::roleId('ROLE_ID_SITE_ADMIN', self::FALLBACK_ROLE_SITE_ADMIN);
        $manager = self::roleId('ROLE_ID_MANAGER', self::FALLBACK_ROLE_MANAGER);
        $subEditor = self::roleId('ROLE_ID_SUB_EDITOR', self::FALLBACK_ROLE_SUB_EDITOR);

        return (bool) $user->hasRole([$siteAdmin, $manager, $subEditor], $contextId)
            || (bool) $user->hasRole([$siteAdmin], self::contextIdNone());
    }

    /**
     * Check whether the user may open and operate KisiTypesetter Studio:
     * - Site Admin, Journal Manager, Section/Sub Editor (including Production Editor when mapped to Manager/Sub-Editor)
     * - Active Assistant UserGroup matching Layout Editor or Production Editor (e.g. OJS default Layout Editor)
     *
     * @param object|null   $user
     * @param int           $contextId
     * @param callable|null $assistantGroupsFetcher Optional callback(int $userId, int $contextId, int $assistantRoleId): array<int, array{names: string[], abbrevs: string[]}>
     */
    public static function userCanAccessStudio($user, int $contextId, ?callable $assistantGroupsFetcher = null): bool
    {
        if (!$user || !is_object($user)) {
            return false;
        }

        if (self::userHasEditorialManagerRole($user, $contextId)) {
            return true;
        }

        $assistantRoleId = self::roleId('ROLE_ID_ASSISTANT', self::FALLBACK_ROLE_ASSISTANT);
        if (method_exists($user, 'hasRole') && !$user->hasRole([$assistantRoleId], $contextId)) {
            return false;
        }

        $userId = method_exists($user, 'getId') ? (int) $user->getId() : 0;
        if ($userId <= 0 || $contextId <= 0) {
            return false;
        }

        $groups = $assistantGroupsFetcher !== null
            ? (array) $assistantGroupsFetcher($userId, $contextId, $assistantRoleId)
            : self::fetchActiveAssistantUserGroups($userId, $contextId, $assistantRoleId);

        foreach ($groups as $group) {
            $names = isset($group['names']) && is_array($group['names']) ? $group['names'] : [];
            $abbrevs = isset($group['abbrevs']) && is_array($group['abbrevs']) ? $group['abbrevs'] : [];
            foreach ($names as $n) {
                if (self::isLayoutOrProductionGroupLabel((string) $n, '')) {
                    return true;
                }
            }
            foreach ($abbrevs as $a) {
                if (self::isLayoutOrProductionGroupLabel('', (string) $a)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Fetch active ROLE_ID_ASSISTANT user groups (localized names + abbrevs) for a user in a journal context.
     *
     * @return array<int, array{names: string[], abbrevs: string[]}>
     */
    protected static function fetchActiveAssistantUserGroups(int $userId, int $contextId, int $assistantRoleId): array
    {
        if (!class_exists('\Illuminate\Support\Facades\DB')) {
            return [];
        }

        try {
            $query = \Illuminate\Support\Facades\DB::table('user_user_groups as uug')
                ->join('user_groups as ug', 'ug.user_group_id', '=', 'uug.user_group_id')
                ->join('user_group_settings as ugs', 'ugs.user_group_id', '=', 'ug.user_group_id')
                ->where('uug.user_id', $userId)
                ->where('ug.context_id', $contextId)
                ->where('ug.role_id', $assistantRoleId)
                ->whereIn('ugs.setting_name', ['name', 'abbrev'])
                ->select(['ug.user_group_id', 'ugs.setting_name', 'ugs.setting_value']);

            if (class_exists('\Illuminate\Support\Facades\Schema')) {
                $now = date('Y-m-d H:i:s');
                if (\Illuminate\Support\Facades\Schema::hasColumn('user_user_groups', 'date_start')) {
                    $query->where(static function ($q) use ($now): void {
                        $q->whereNull('uug.date_start')->orWhere('uug.date_start', '<=', $now);
                    });
                }
                if (\Illuminate\Support\Facades\Schema::hasColumn('user_user_groups', 'date_end')) {
                    $query->where(static function ($q) use ($now): void {
                        $q->whereNull('uug.date_end')->orWhere('uug.date_end', '>=', $now);
                    });
                }
            }

            $rows = $query->get();
            $grouped = [];
            foreach ($rows as $row) {
                $gid = (int) ($row->user_group_id ?? 0);
                $sName = (string) ($row->setting_name ?? '');
                $sVal = trim((string) ($row->setting_value ?? ''));
                if ($gid <= 0 || $sVal === '') {
                    continue;
                }
                if (!isset($grouped[$gid])) {
                    $grouped[$gid] = ['names' => [], 'abbrevs' => []];
                }
                if ($sName === 'name') {
                    $grouped[$gid]['names'][] = $sVal;
                } elseif ($sName === 'abbrev') {
                    $grouped[$gid]['abbrevs'][] = $sVal;
                }
            }

            return array_values($grouped);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Build a safe OJS LoginHandler `source` relative path (must match `#^/\w#`) pointing directly
     * back to KisiTypesetter Studio after authentication (bypassing the OJS Dashboard).
     */
    public static function buildLoginSourcePath(string $requestUri, string $fallbackStudioUrl = ''): string
    {
        $candidates = [];

        $reqTrim = trim($requestUri);
        if ($reqTrim !== '' && !str_starts_with($reqTrim, '//') && stripos($reqTrim, 'kisiTypesetter') !== false) {
            $reqPath = (string) parse_url($reqTrim, PHP_URL_PATH);
            $reqQuery = (string) parse_url($reqTrim, PHP_URL_QUERY);
            if ($reqPath !== '') {
                $candidates[] = $reqPath . ($reqQuery !== '' ? ('?' . $reqQuery) : '');
            }
        }

        $fbTrim = trim($fallbackStudioUrl);
        if ($fbTrim !== '') {
            $fbPath = (string) parse_url($fbTrim, PHP_URL_PATH);
            $fbQuery = (string) parse_url($fbTrim, PHP_URL_QUERY);
            if ($fbPath !== '') {
                $candidates[] = $fbPath . ($fbQuery !== '' ? ('?' . $fbQuery) : '');
            }
        }

        foreach ($candidates as $cand) {
            if (!str_starts_with($cand, '//') && preg_match('#^/\w#', $cand) === 1) {
                return $cand;
            }
        }

        return '';
    }
}
