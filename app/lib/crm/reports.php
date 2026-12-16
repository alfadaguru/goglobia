<?php
// app/lib/crm/reports.php — Care CRM reporting (Tier-1 gap fix).
//
// READ-ONLY analytics over data the CRM already captures: crm_cases,
// crm_case_participants, tickets. No new tables, no new writes. Every function
// takes a day window [$fromSql, $toSql] (inclusive date strings 'Y-m-d') and is
// fail-soft (returns a safe empty shape on any DB error — a report must never blank
// the admin). All global + function_exists-guarded; loaded in config.php.
//
// Metrics: volume (opened/resolved), resolution + first-response time, SLA
// attainment, per-agent performance, per-channel split, status backlog, and a
// daily opened-vs-resolved trend series.
//
// NOTE: bootstrap-adjacent library — NO @$SECURE guard (kills the app at boot).

if (!function_exists('crm_reports_window')) {
    /** Normalise a {from,to} request (defaults to last 30 days) → safe Y-m-d bounds. */
    function crm_reports_window(?string $from, ?string $to): array
    {
        $re = '/^\d{4}-\d{2}-\d{2}$/';
        $toD   = ($to  && preg_match($re, $to))  ? $to  : date('Y-m-d');
        $fromD = ($from && preg_match($re, $from)) ? $from : date('Y-m-d', strtotime($toD . ' -29 days'));
        if ($fromD > $toD) { [$fromD, $toD] = [$toD, $fromD]; }
        return [$fromD . ' 00:00:00', $toD . ' 23:59:59', $fromD, $toD];
    }
}

if (!function_exists('crm_reports_summary')) {
    /**
     * Headline KPIs for the window:
     *   opened, resolved, still_open (backlog as of now), avg/median resolution
     *   hours, avg first-response minutes, sla_met, sla_breached, sla_attainment_pct.
     */
    function crm_reports_summary($db, string $fromSql, string $toSql): array
    {
        $out = [
            'opened' => 0, 'resolved' => 0, 'open_now' => 0,
            'avg_resolution_h' => null, 'median_resolution_h' => null,
            'avg_first_response_m' => null,
            'sla_met' => 0, 'sla_breached' => 0, 'sla_attainment_pct' => null,
        ];
        try {
            $out['opened']   = (int) $db->count('crm_cases', ['created_at[<>]' => [$fromSql, $toSql]]);
            $out['resolved'] = (int) $db->count('crm_cases', ['AND' => ['resolved_at[<>]' => [$fromSql, $toSql], 'resolved_at[!]' => null]]);
            $out['open_now'] = (int) $db->count('crm_cases', ['status[!]' => ['resolved', 'closed']]);

            // Resolution times (hours) for cases resolved IN the window.
            $res = $db->select('crm_cases', ['created_at', 'resolved_at'],
                ['AND' => ['resolved_at[<>]' => [$fromSql, $toSql], 'resolved_at[!]' => null], 'LIMIT' => 20000]) ?: [];
            $hrs = [];
            foreach ($res as $r) {
                $a = strtotime((string) $r['created_at']); $b = strtotime((string) $r['resolved_at']);
                if ($a && $b && $b >= $a) { $hrs[] = ($b - $a) / 3600; }
            }
            if ($hrs) {
                $out['avg_resolution_h'] = round(array_sum($hrs) / count($hrs), 1);
                sort($hrs); $m = count($hrs);
                $out['median_resolution_h'] = round($m % 2 ? $hrs[(int) ($m / 2)] : ($hrs[$m / 2 - 1] + $hrs[$m / 2]) / 2, 1);
            }

            // SLA attainment: resolved cases that beat / missed sla_due_at.
            $slaRows = $db->select('crm_cases', ['sla_due_at', 'resolved_at'],
                ['AND' => ['resolved_at[<>]' => [$fromSql, $toSql], 'resolved_at[!]' => null, 'sla_due_at[!]' => null], 'LIMIT' => 20000]) ?: [];
            foreach ($slaRows as $r) {
                $due = strtotime((string) $r['sla_due_at']); $rv = strtotime((string) $r['resolved_at']);
                if ($due && $rv) { if ($rv <= $due) { $out['sla_met']++; } else { $out['sla_breached']++; } }
            }
            $slaTotal = $out['sla_met'] + $out['sla_breached'];
            if ($slaTotal > 0) { $out['sla_attainment_pct'] = round(100 * $out['sla_met'] / $slaTotal, 1); }

            // First-response (minutes): first staff 'replied'/'took_over' on cases
            // OPENED in the window, vs the case's created_at.
            $cases = $db->select('crm_cases', ['case_ref', 'created_at'],
                ['AND' => ['created_at[<>]' => [$fromSql, $toSql]], 'LIMIT' => 20000]) ?: [];
            $frs = [];
            foreach ($cases as $c) {
                $first = $db->get('crm_case_participants', ['created_at'], [
                    'AND' => ['case_ref' => $c['case_ref'], 'action' => ['replied', 'took_over']],
                    'ORDER' => ['id' => 'ASC'],
                ]);
                if ($first) {
                    $a = strtotime((string) $c['created_at']); $b = strtotime((string) $first['created_at']);
                    if ($a && $b && $b >= $a) { $frs[] = ($b - $a) / 60; }
                }
            }
            if ($frs) { $out['avg_first_response_m'] = round(array_sum($frs) / count($frs), 1); }
        } catch (\Throwable $e) { error_log('crm_reports_summary: ' . $e->getMessage()); }
        return $out;
    }
}

if (!function_exists('crm_reports_by_channel')) {
    /** Opened-case counts grouped by channel for the window (desc). */
    function crm_reports_by_channel($db, string $fromSql, string $toSql): array
    {
        $out = [];
        try {
            $rows = $db->select('crm_cases', ['channel', 'status'],
                ['AND' => ['created_at[<>]' => [$fromSql, $toSql]], 'LIMIT' => 50000]) ?: [];
            foreach ($rows as $r) {
                $ch = (string) ($r['channel'] ?? '') ?: 'other';
                if (!isset($out[$ch])) { $out[$ch] = ['channel' => $ch, 'total' => 0, 'open' => 0]; }
                $out[$ch]['total']++;
                if (!in_array((string) ($r['status'] ?? ''), ['resolved', 'closed'], true)) { $out[$ch]['open']++; }
            }
            usort($out, fn($a, $b) => $b['total'] <=> $a['total']);
        } catch (\Throwable $e) { error_log('crm_reports_by_channel: ' . $e->getMessage()); }
        return array_values($out);
    }
}

if (!function_exists('crm_reports_by_agent')) {
    /** Per-agent performance: cases resolved in window + avg resolution hours. */
    function crm_reports_by_agent($db, string $fromSql, string $toSql): array
    {
        $agents = [];
        try {
            $rows = $db->select('crm_cases', ['resolved_by', 'created_at', 'resolved_at'],
                ['AND' => ['resolved_at[<>]' => [$fromSql, $toSql], 'resolved_at[!]' => null, 'resolved_by[!]' => null], 'LIMIT' => 20000]) ?: [];
            foreach ($rows as $r) {
                $uid = (string) $r['resolved_by']; if ($uid === '') { continue; }
                if (!isset($agents[$uid])) { $agents[$uid] = ['staff_id' => $uid, 'name' => '', 'resolved' => 0, '_hrs' => []]; }
                $agents[$uid]['resolved']++;
                $a = strtotime((string) $r['created_at']); $b = strtotime((string) $r['resolved_at']);
                if ($a && $b && $b >= $a) { $agents[$uid]['_hrs'][] = ($b - $a) / 3600; }
            }
            foreach ($agents as $uid => &$ag) {
                $ag['avg_resolution_h'] = $ag['_hrs'] ? round(array_sum($ag['_hrs']) / count($ag['_hrs']), 1) : null;
                unset($ag['_hrs']);
                // Resolve a display name (fail-soft).
                try {
                    $u = $db->get('users', ['first_name', 'last_name', 'title'], ['user_id' => $uid]);
                    if ($u) { $ag['name'] = trim(((string) ($u['title'] ?? '')) ?: (((string) ($u['first_name'] ?? '')) . ' ' . ((string) ($u['last_name'] ?? '')))); }
                } catch (\Throwable $e) {}
                if ($ag['name'] === '') { $ag['name'] = $uid; }
            }
            unset($ag);
            usort($agents, fn($a, $b) => $b['resolved'] <=> $a['resolved']);
        } catch (\Throwable $e) { error_log('crm_reports_by_agent: ' . $e->getMessage()); }
        return array_values($agents);
    }
}

if (!function_exists('crm_reports_trend')) {
    /** Daily opened vs resolved series across the window (for the chart). */
    function crm_reports_trend($db, string $fromSql, string $toSql, string $fromD, string $toD): array
    {
        // Seed every day so the chart has no gaps.
        $days = [];
        for ($d = strtotime($fromD); $d <= strtotime($toD); $d += 86400) {
            $days[date('Y-m-d', $d)] = ['date' => date('Y-m-d', $d), 'opened' => 0, 'resolved' => 0];
        }
        // Cap the span so an absurd range can't explode the array.
        if (count($days) > 180) { $days = array_slice($days, -180, null, true); }
        try {
            foreach ($db->select('crm_cases', ['created_at'], ['AND' => ['created_at[<>]' => [$fromSql, $toSql]], 'LIMIT' => 50000]) ?: [] as $r) {
                $k = substr((string) $r['created_at'], 0, 10); if (isset($days[$k])) { $days[$k]['opened']++; }
            }
            foreach ($db->select('crm_cases', ['resolved_at'], ['AND' => ['resolved_at[<>]' => [$fromSql, $toSql], 'resolved_at[!]' => null], 'LIMIT' => 50000]) ?: [] as $r) {
                $k = substr((string) $r['resolved_at'], 0, 10); if (isset($days[$k])) { $days[$k]['resolved']++; }
            }
        } catch (\Throwable $e) { error_log('crm_reports_trend: ' . $e->getMessage()); }
        return array_values($days);
    }
}

if (!function_exists('crm_reports_status_mix')) {
    /** Current backlog by status (as of now, not windowed — a live snapshot). */
    function crm_reports_status_mix($db): array
    {
        $out = ['open' => 0, 'pending' => 0, 'resolved' => 0, 'closed' => 0, 'other' => 0];
        try {
            foreach ($db->select('crm_cases', ['status'], ['LIMIT' => 100000]) ?: [] as $r) {
                $s = (string) ($r['status'] ?? '');
                if (isset($out[$s])) { $out[$s]++; } else { $out['other']++; }
            }
        } catch (\Throwable $e) { error_log('crm_reports_status_mix: ' . $e->getMessage()); }
        return $out;
    }
}
