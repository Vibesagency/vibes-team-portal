<?php
/**
 * Vibes Office — the always-on virtual office feature.
 *
 * Covers:
 *  - Desktop-app login (username/password → a long-lived bearer token), so the
 *    Electron app can authenticate without a browser cookie jar.
 *  - Room management (admin only): rooms are just named Jitsi rooms; the
 *    actual video/audio runs on Jitsi's free public server, this plugin only
 *    tracks who is in which room and for how long.
 *  - Presence pings and (optionally) periodic snapshot uploads from the
 *    desktop app, so admins can see who is in the office right now and
 *    review a light attendance/analytics history.
 *
 * Privacy note: snapshots are stored outside the public uploads path and are
 * only ever served back through the gated /office/snapshots/{id} endpoint to
 * someone with the vtp_manage_office capability — never a public URL.
 */

if (!defined('ABSPATH')) {
    exit;
}

class VTP_Office {
    private const NS = 'vibes/v1';
    private const TOKEN_TTL_DAYS = 30;
    private const STALE_SESSION_MINUTES = 20; // no ping in this long => treat as ended
    private const SNAPSHOT_RETENTION_DAYS = 30;
    private const SNAPSHOT_MAX_BYTES = 1.5 * 1024 * 1024;

    public static function boot(): void {
        add_action('rest_api_init', [self::class, 'routes']);
        add_action('init', [self::class, 'maybe_schedule_cleanup']);
        add_action('vtp_office_cleanup', [self::class, 'cleanup']);
    }

    // ----------------------------- helpers -----------------------------

    private static function table(string $name): string {
        global $wpdb;
        return $wpdb->prefix . 'vtp_' . $name;
    }

    private static function body(WP_REST_Request $request): array {
        $body = $request->get_json_params();
        return is_array($body) ? $body : $request->get_params();
    }

    private static function error(string $code, string $message, int $status = 400): WP_Error {
        return new WP_Error($code, $message, ['status' => $status]);
    }

    /** VPM_Permissions::audit() lives in the (usually co-installed) Vibes Portal
     *  Modules plugin. Guard the call so Office still works standalone. */
    private static function audit(string $action, string $object_type, int $object_id = 0, array $details = []): void {
        if (class_exists('VPM_Permissions') && method_exists('VPM_Permissions', 'audit')) {
            VPM_Permissions::audit('office', $action, $object_type, $object_id, $details);
        }
    }

    /** Per-account access toggle, on top of the role capability. Unset meta
     *  = enabled (so existing employees keep working as they do today);
     *  only an explicit '0' turns a specific account off. New employees
     *  are created with this explicitly set to '0' (see class-vtp-rest.php),
     *  so going forward an admin has to turn each new account ON. */
    private static function office_access_enabled(int $user_id): bool {
        $meta = get_user_meta($user_id, 'vtp_office_enabled', true);
        return $meta !== '0';
    }

    private static function office_users_can(int $user_id): bool {
        return user_can($user_id, 'vtp_use_office') && self::office_access_enabled($user_id);
    }

    public static function logged_in_office(): bool {
        return is_user_logged_in() && self::office_users_can(get_current_user_id());
    }

    public static function manage_office(): bool {
        return current_user_can('vtp_manage_office');
    }

    /** Resolve the bearer token on the request to a user id, or null. */
    private static function token_user_id(WP_REST_Request $request): ?int {
        global $wpdb;
        $header = (string) $request->get_header('authorization');
        $token = '';
        if ($header && stripos($header, 'bearer ') === 0) {
            $token = trim(substr($header, 7));
        }
        if (!$token) {
            $token = (string) $request->get_header('x-vibes-office-token');
        }
        if (!$token) return null;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT id, user_id FROM ' . self::table('office_tokens') . ' WHERE token=%s AND revoked_at IS NULL AND expires_at > %s',
            $token,
            current_time('mysql')
        ), ARRAY_A);
        if (!$row) return null;
        $wpdb->update(self::table('office_tokens'), ['last_used_at' => current_time('mysql')], ['id' => (int) $row['id']]);
        return (int) $row['user_id'];
    }

    /** Permission callback: a valid device token is required. */
    public static function device_auth(WP_REST_Request $request): bool {
        $user_id = self::token_user_id($request);
        if (!$user_id) return false;
        $request->set_param('__office_user_id', $user_id);
        return self::office_users_can($user_id);
    }

    private static function current_office_user(WP_REST_Request $request): int {
        $id = (int) $request->get_param('__office_user_id');
        return $id ?: get_current_user_id();
    }

    private static function user_payload(WP_User $user): array {
        return [
            'id' => (int) $user->ID,
            'name' => $user->display_name,
            'email' => $user->user_email,
            'avatarUrl' => method_exists('VTP_REST', 'avatar_url') ? VTP_REST::avatar_url((int) $user->ID) : get_avatar_url($user->ID),
        ];
    }

    // ----------------------------- routes -----------------------------

    public static function routes(): void {
        register_rest_route(self::NS, '/office/login', [
            'methods' => 'POST', 'callback' => [self::class, 'login'], 'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::NS, '/office/logout', [
            'methods' => 'POST', 'callback' => [self::class, 'logout'], 'permission_callback' => [self::class, 'device_auth'],
        ]);
        register_rest_route(self::NS, '/office/rooms', [
            ['methods' => 'GET', 'callback' => [self::class, 'rooms_list'], 'permission_callback' => [self::class, 'require_any_office_auth']],
            ['methods' => 'POST', 'callback' => [self::class, 'rooms_create'], 'permission_callback' => [self::class, 'manage_office']],
        ]);
        register_rest_route(self::NS, '/office/rooms/(?P<id>\d+)', [
            ['methods' => 'PATCH', 'callback' => [self::class, 'rooms_update'], 'permission_callback' => [self::class, 'manage_office']],
            ['methods' => 'DELETE', 'callback' => [self::class, 'rooms_delete'], 'permission_callback' => [self::class, 'manage_office']],
        ]);
        register_rest_route(self::NS, '/office/presence', [
            'methods' => 'POST', 'callback' => [self::class, 'presence_ping'], 'permission_callback' => [self::class, 'device_auth'],
        ]);
        register_rest_route(self::NS, '/office/snapshot', [
            'methods' => 'POST', 'callback' => [self::class, 'snapshot_upload'], 'permission_callback' => [self::class, 'device_auth'],
        ]);
        register_rest_route(self::NS, '/office/analytics', [
            'methods' => 'GET', 'callback' => [self::class, 'analytics'], 'permission_callback' => [self::class, 'manage_office'],
        ]);
        register_rest_route(self::NS, '/office/online', [
            'methods' => 'GET', 'callback' => [self::class, 'online_now'], 'permission_callback' => [self::class, 'require_any_office_auth'],
        ]);
        register_rest_route(self::NS, '/office/notifications', [
            'methods' => 'GET', 'callback' => [self::class, 'notifications'], 'permission_callback' => [self::class, 'device_auth'],
        ]);
        register_rest_route(self::NS, '/office/notifications/(?P<id>\d+)/ack', [
            'methods' => 'POST', 'callback' => [self::class, 'notification_ack'], 'permission_callback' => [self::class, 'device_auth'],
        ]);
        register_rest_route(self::NS, '/office/tasks', [
            'methods' => 'GET', 'callback' => [self::class, 'my_tasks'], 'permission_callback' => [self::class, 'device_auth'],
        ]);
        register_rest_route(self::NS, '/office/tasks/(?P<id>\d+)/accept', [
            'methods' => 'POST', 'callback' => [self::class, 'accept_task_route'], 'permission_callback' => [self::class, 'device_auth'],
        ]);
        register_rest_route(self::NS, '/office/employees', [
            'methods' => 'GET', 'callback' => [self::class, 'employees_list'], 'permission_callback' => [self::class, 'manage_office'],
        ]);
        register_rest_route(self::NS, '/office/employees/(?P<id>\d+)', [
            'methods' => 'PATCH', 'callback' => [self::class, 'employees_update'], 'permission_callback' => [self::class, 'manage_office'],
        ]);
        register_rest_route(self::NS, '/office/snapshots/(?P<id>\d+)', [
            'methods' => 'GET', 'callback' => [self::class, 'snapshot_serve'], 'permission_callback' => [self::class, 'manage_office'],
        ]);
    }

    public static function require_any_office_auth(WP_REST_Request $request): bool {
        return self::device_auth($request) || self::logged_in_office();
    }

    // ----------------------------- login/logout -----------------------------

    public static function login(WP_REST_Request $request) {
        global $wpdb;
        $body = self::body($request);
        $username = sanitize_user((string) ($body['username'] ?? ''), true);
        $password = (string) ($body['password'] ?? '');
        $device_label = sanitize_text_field((string) ($body['deviceLabel'] ?? ''));
        if ($username === '' || $password === '') return self::error('missing_credentials', 'Enter your username and password.', 400);

        $user = wp_authenticate($username, $password);
        if (is_wp_error($user)) {
            // Don't reveal which half of the credential was wrong.
            return self::error('invalid_login', 'Incorrect username or password.', 401);
        }
        if (!self::office_users_can((int) $user->ID)) {
            return self::error('not_authorized', 'This account is not set up for Vibes Office.', 403);
        }

        $token = bin2hex(random_bytes(32));
        $now = current_time('mysql');
        $expires = gmdate('Y-m-d H:i:s', time() + self::TOKEN_TTL_DAYS * DAY_IN_SECONDS);
        $wpdb->insert(self::table('office_tokens'), [
            'token' => $token,
            'user_id' => (int) $user->ID,
            'device_label' => $device_label,
            'created_at' => $now,
            'expires_at' => $expires,
        ]);

        self::audit('device_login', 'user', (int) $user->ID, ['device' => $device_label]);

        return rest_ensure_response([
            'token' => $token,
            'expiresAt' => $expires,
            'user' => self::user_payload($user),
        ]);
    }

    public static function logout(WP_REST_Request $request) {
        global $wpdb;
        $user_id = self::current_office_user($request);
        $body = self::body($request);
        self::end_open_sessions($user_id, sanitize_key((string) ($body['reason'] ?? 'manual')));

        $header = (string) $request->get_header('authorization');
        $token = (stripos($header, 'bearer ') === 0) ? trim(substr($header, 7)) : (string) $request->get_header('x-vibes-office-token');
        if ($token) {
            $wpdb->update(self::table('office_tokens'), ['revoked_at' => current_time('mysql')], ['token' => $token]);
        }
        return rest_ensure_response(['ok' => true]);
    }

    // ----------------------------- rooms -----------------------------

    private static function room_row(array $row): array {
        return [
            'id' => (int) $row['id'],
            'slug' => $row['slug'],
            'label' => $row['label'],
            'jitsiRoom' => $row['jitsi_room'],
        ];
    }

    public static function rooms_list() {
        global $wpdb;
        $rows = $wpdb->get_results('SELECT * FROM ' . self::table('office_rooms') . ' WHERE is_active=1 ORDER BY sort_order ASC, id ASC', ARRAY_A);
        return rest_ensure_response(array_map([self::class, 'room_row'], $rows ?: []));
    }

    public static function rooms_create(WP_REST_Request $request) {
        global $wpdb;
        $body = self::body($request);
        $label = sanitize_text_field((string) ($body['label'] ?? ''));
        if ($label === '') return self::error('missing_label', 'Give the room a name.', 400);
        $slug = sanitize_title($label);
        $base_slug = $slug ?: 'room';
        $n = 2;
        while ((int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . self::table('office_rooms') . ' WHERE slug=%s', $slug))) {
            $slug = $base_slug . '-' . $n++;
        }
        $jitsi_room = 'VibesAgency-' . preg_replace('/[^A-Za-z0-9]/', '', ucwords(str_replace('-', ' ', $base_slug))) . '-' . bin2hex(random_bytes(5));
        $max_order = (int) $wpdb->get_var('SELECT MAX(sort_order) FROM ' . self::table('office_rooms'));
        $wpdb->insert(self::table('office_rooms'), [
            'slug' => $slug, 'label' => $label, 'jitsi_room' => $jitsi_room,
            'sort_order' => $max_order + 1, 'is_active' => 1,
            'created_by' => get_current_user_id(), 'created_at' => current_time('mysql'),
        ]);
        self::audit('room_created', 'room', (int) $wpdb->insert_id, ['label' => $label]);
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('office_rooms') . ' WHERE id=%d', $wpdb->insert_id), ARRAY_A);
        return new WP_REST_Response(self::room_row($row), 201);
    }

    public static function rooms_update(WP_REST_Request $request) {
        global $wpdb;
        $id = (int) $request['id'];
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('office_rooms') . ' WHERE id=%d', $id), ARRAY_A);
        if (!$row) return self::error('not_found', 'Room not found.', 404);
        $body = self::body($request);
        $update = [];
        if (isset($body['label'])) $update['label'] = sanitize_text_field((string) $body['label']);
        if (isset($body['isActive'])) $update['is_active'] = $body['isActive'] ? 1 : 0;
        if ($update) $wpdb->update(self::table('office_rooms'), $update, ['id' => $id]);
        self::audit('room_updated', 'room', $id, $update);
        $fresh = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('office_rooms') . ' WHERE id=%d', $id), ARRAY_A);
        return rest_ensure_response(self::room_row($fresh));
    }

    public static function rooms_delete(WP_REST_Request $request) {
        global $wpdb;
        $id = (int) $request['id'];
        $wpdb->update(self::table('office_rooms'), ['is_active' => 0], ['id' => $id]);
        self::audit('room_deleted', 'room', $id);
        return rest_ensure_response(['deleted' => true]);
    }

    // ----------------------------- employee access -----------------------------
    // Vibes Office is only ever available to Vibes accounts (Employee/Manager/
    // Administrator roles carry the vtp_use_office capability). On top of that,
    // each individual account needs the admin's explicit go-ahead before it can
    // actually sign into the desktop app — this is that on/off list.

    public static function employees_list() {
        $users = get_users(['role__in' => ['administrator', 'vibes_manager', 'vibes_employee'], 'orderby' => 'display_name']);
        $out = [];
        foreach ($users as $user) {
            $uid = (int) $user->ID;
            if (!user_can($uid, 'vtp_use_office')) continue; // not an Office-eligible role at all
            $out[] = [
                'userId' => $uid,
                'name' => $user->display_name,
                'email' => $user->user_email,
                'avatarUrl' => method_exists('VTP_REST', 'avatar_url') ? VTP_REST::avatar_url($uid) : get_avatar_url($uid),
                'officeEnabled' => self::office_access_enabled($uid),
            ];
        }
        return rest_ensure_response($out);
    }

    public static function employees_update(WP_REST_Request $request) {
        $id = (int) $request['id'];
        $user = get_user_by('id', $id);
        if (!$user || !user_can($id, 'vtp_use_office')) return self::error('not_found', 'Employee not found.', 404);
        $body = self::body($request);
        if (!array_key_exists('enabled', $body)) return self::error('missing_enabled', 'Say whether to enable or disable access.', 400);
        $enabled = !empty($body['enabled']) && $body['enabled'] !== 'false';
        update_user_meta($id, 'vtp_office_enabled', $enabled ? '1' : '0');
        if (!$enabled) {
            // Revoking access also ends anything currently open for them.
            global $wpdb;
            $wpdb->update(self::table('office_tokens'), ['revoked_at' => current_time('mysql')], ['user_id' => $id]);
            self::end_open_sessions($id, 'access_revoked');
        }
        self::audit($enabled ? 'office_access_granted' : 'office_access_revoked', 'user', $id);
        return rest_ensure_response(['userId' => $id, 'officeEnabled' => $enabled]);
    }

    // ----------------------------- presence -----------------------------

    private static function end_open_sessions(int $user_id, string $reason = 'manual'): void {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table('office_sessions') . " SET ended_at=%s, ended_reason=%s WHERE user_id=%d AND ended_at IS NULL",
            current_time('mysql'), $reason, $user_id
        ));
    }

    /** Lazily close any session across all users that hasn't pinged in a while. */
    private static function sweep_stale_sessions(): void {
        global $wpdb;
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::STALE_SESSION_MINUTES * MINUTE_IN_SECONDS);
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table('office_sessions') . " SET ended_at=last_ping_at, ended_reason='stale' WHERE ended_at IS NULL AND last_ping_at < %s",
            $cutoff
        ));
    }

    public static function presence_ping(WP_REST_Request $request) {
        global $wpdb;
        $user_id = self::current_office_user($request);
        $body = self::body($request);
        $room_id = absint($body['roomId'] ?? 0) ?: null;
        $status = in_array($body['status'] ?? 'online', ['online', 'away'], true) ? $body['status'] : 'online';
        $now = current_time('mysql');

        self::sweep_stale_sessions();

        $open = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . self::table('office_sessions') . ' WHERE user_id=%d AND ended_at IS NULL ORDER BY id DESC LIMIT 1',
            $user_id
        ), ARRAY_A);

        if ($open && $room_id && (int) $open['room_id'] !== (int) $room_id) {
            // Switched rooms: close the old session, open a fresh one.
            $wpdb->update(self::table('office_sessions'), ['ended_at' => $now, 'ended_reason' => 'room_switch'], ['id' => (int) $open['id']]);
            $open = null;
        }

        if (!$open) {
            $wpdb->insert(self::table('office_sessions'), [
                'user_id' => $user_id, 'room_id' => $room_id, 'status' => $status,
                'started_at' => $now, 'last_ping_at' => $now,
            ]);
            $session_id = (int) $wpdb->insert_id;
        } else {
            $session_id = (int) $open['id'];
            $wpdb->update(self::table('office_sessions'), ['last_ping_at' => $now, 'status' => $status], ['id' => $session_id]);
        }

        return rest_ensure_response(['sessionId' => $session_id, 'ok' => true]);
    }

    // ----------------------------- snapshots -----------------------------

    private static function snapshot_dir(): string {
        $upload = wp_upload_dir();
        $dir = trailingslashit($upload['basedir']) . 'vtp-office-snapshots/';
        if (!file_exists($dir)) {
            wp_mkdir_p($dir);
            // Defense in depth: keep this folder out of direct public reach even
            // if something else on the server ever lists wp-content/uploads.
            file_put_contents($dir . '.htaccess', "Deny from all\n");
            file_put_contents($dir . 'index.php', "<?php\n// Silence is golden.\n");
        }
        return $dir;
    }

    public static function snapshot_upload(WP_REST_Request $request) {
        global $wpdb;
        $user_id = self::current_office_user($request);
        $files = $request->get_file_params();
        if (empty($files['image']) || !is_array($files['image'])) return self::error('missing_image', 'No image received.', 400);
        $file = $files['image'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return self::error('upload_error', 'The image upload failed.', 400);
        if ((int) ($file['size'] ?? 0) > self::SNAPSHOT_MAX_BYTES) return self::error('too_large', 'Image is too large.', 400);

        $info = @getimagesize($file['tmp_name']);
        if (!$info || !in_array($info['mime'], ['image/jpeg', 'image/png'], true)) {
            return self::error('invalid_image', 'Only JPEG or PNG snapshots are accepted.', 400);
        }
        $ext = $info['mime'] === 'image/png' ? 'png' : 'jpg';

        $body = self::body($request);
        $face_detected = !empty($body['faceDetected']) && $body['faceDetected'] !== 'false';
        $session_id = absint($body['sessionId'] ?? 0);
        if (!$session_id) {
            $open = $wpdb->get_row($wpdb->prepare('SELECT id FROM ' . self::table('office_sessions') . ' WHERE user_id=%d AND ended_at IS NULL ORDER BY id DESC LIMIT 1', $user_id), ARRAY_A);
            $session_id = $open ? (int) $open['id'] : 0;
        }
        if (!$session_id) return self::error('no_session', 'No active office session for this snapshot.', 400);

        $dir = self::snapshot_dir();
        $sub = gmdate('Y/m/');
        if (!file_exists($dir . $sub)) wp_mkdir_p($dir . $sub);
        $filename = $sub . wp_generate_password(24, false, false) . '.' . $ext;
        $full_path = $dir . $filename;
        if (!@move_uploaded_file($file['tmp_name'], $full_path)) {
            // Fall back for non-standard upload contexts (e.g. tests).
            if (!@rename($file['tmp_name'], $full_path)) return self::error('save_failed', 'Could not save the snapshot.', 500);
        }

        $wpdb->insert(self::table('office_snapshots'), [
            'session_id' => $session_id, 'user_id' => $user_id,
            'face_detected' => $face_detected ? 1 : 0,
            'file_path' => $filename, 'captured_at' => current_time('mysql'),
        ]);

        return rest_ensure_response(['id' => (int) $wpdb->insert_id, 'ok' => true]);
    }

    public static function snapshot_serve(WP_REST_Request $request) {
        global $wpdb;
        $id = (int) $request['id'];
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('office_snapshots') . ' WHERE id=%d', $id), ARRAY_A);
        if (!$row) return self::error('not_found', 'Snapshot not found.', 404);
        $path = self::snapshot_dir() . $row['file_path'];
        if (!file_exists($path)) return self::error('not_found', 'Snapshot file is missing.', 404);
        $mime = str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg';
        $response = new WP_REST_Response(file_get_contents($path), 200);
        $response->header('Content-Type', $mime);
        $response->header('Cache-Control', 'private, max-age=600');
        return $response;
    }

    // ----------------------------- analytics -----------------------------

    public static function analytics(WP_REST_Request $request) {
        global $wpdb;
        self::sweep_stale_sessions();
        $date = sanitize_text_field((string) ($request->get_param('date') ?: wp_date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = wp_date('Y-m-d');
        $day_start = $date . ' 00:00:00';
        $day_end = $date . ' 23:59:59';

        $employees = get_users(['role__in' => ['administrator', 'vibes_manager', 'vibes_employee'], 'orderby' => 'display_name']);
        $S = self::table('office_sessions');
        $R = self::table('office_rooms');
        $N = self::table('office_snapshots');

        $out = [];
        foreach ($employees as $user) {
            if (!user_can((int) $user->ID, 'vtp_use_office')) continue;
            $uid = (int) $user->ID;

            $sessions = $wpdb->get_results($wpdb->prepare(
                "SELECT s.*, r.label room_label FROM {$S} s LEFT JOIN {$R} r ON r.id=s.room_id
                 WHERE s.user_id=%d AND s.started_at <= %s AND (s.ended_at IS NULL OR s.ended_at >= %s)
                 ORDER BY s.started_at ASC",
                $uid, $day_end, $day_start
            ), ARRAY_A) ?: [];

            $seconds = 0;
            $current_room = null;
            $is_online_now = false;
            foreach ($sessions as $s) {
                $start = max(strtotime($s['started_at']), strtotime($day_start));
                $end = $s['ended_at'] ? min(strtotime($s['ended_at']), strtotime($day_end)) : min(time(), strtotime($day_end));
                $seconds += max(0, $end - $start);
                if (!$s['ended_at']) {
                    $is_online_now = true;
                    $current_room = $s['room_label'];
                }
            }

            $last_snapshot = $wpdb->get_row($wpdb->prepare(
                "SELECT id, face_detected, captured_at FROM {$N} WHERE user_id=%d ORDER BY id DESC LIMIT 1", $uid
            ), ARRAY_A);
            $snapshot_count = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$N} WHERE user_id=%d AND captured_at BETWEEN %s AND %s", $uid, $day_start, $day_end
            ));

            $out[] = [
                'userId' => $uid,
                'name' => $user->display_name,
                'avatarUrl' => method_exists('VTP_REST', 'avatar_url') ? VTP_REST::avatar_url($uid) : get_avatar_url($uid),
                'onlineNow' => $is_online_now,
                'currentRoom' => $current_room,
                'secondsToday' => $seconds,
                'snapshotCount' => $snapshot_count,
                'lastSnapshot' => $last_snapshot ? [
                    'id' => (int) $last_snapshot['id'],
                    'faceDetected' => (bool) $last_snapshot['face_detected'],
                    'capturedAt' => $last_snapshot['captured_at'],
                ] : null,
            ];
        }

        usort($out, static fn($a, $b) => $b['secondsToday'] <=> $a['secondsToday']);
        return rest_ensure_response(['date' => $date, 'employees' => $out]);
    }

    /** Light "who's online now" view for any employee — no seconds, no snapshots. */
    public static function online_now() {
        global $wpdb;
        self::sweep_stale_sessions();
        $S = self::table('office_sessions');
        $R = self::table('office_rooms');
        $rows = $wpdb->get_results(
            "SELECT s.user_id, r.label room_label FROM {$S} s LEFT JOIN {$R} r ON r.id=s.room_id WHERE s.ended_at IS NULL",
            ARRAY_A
        ) ?: [];
        $by_user = [];
        foreach ($rows as $row) $by_user[(int) $row['user_id']] = $row['room_label'];
        $out = [];
        foreach ($by_user as $uid => $room_label) {
            $user = get_user_by('id', $uid);
            if (!$user) continue;
            $out[] = [
                'userId' => $uid,
                'name' => $user->display_name,
                'avatarUrl' => method_exists('VTP_REST', 'avatar_url') ? VTP_REST::avatar_url($uid) : get_avatar_url($uid),
                'onlineNow' => true,
                'currentRoom' => $room_label,
            ];
        }
        return rest_ensure_response(['employees' => $out]);
    }

    /** Mirrors portal.js's own `targetFor()` so a notification opens to the
     *  same place from the desktop app as it would from the web bell. Kept
     *  as the one source of truth the device can just consume as data,
     *  instead of guessing the portal's routes itself. */
    private static function notification_portal_path(string $type, string $object_type, int $object_id): string {
        if ($object_type === 'leave' || strpos($type, 'leave_') === 0) return '#leave';
        if ($object_type === 'task' || strpos($type, 'task_') === 0) return '#tasks?task=' . $object_id;
        if ($object_type === 'inquiry' || strpos($type, 'inquiry') !== false) return '#inquiries';
        if ($object_type === 'quotation' || strpos($type, 'quotation') !== false) return '#quotations';
        if ($object_type === 'invoice' || strpos($type, 'invoice') !== false) return '#invoices';
        if ($object_type === 'project' || strpos($type, 'project') !== false) return '#projects';
        if ($object_type === 'announcement' || strpos($type, 'announcement') !== false) return '#announcements';
        return '#dashboard';
    }

    /** Lets the desktop app poll for anything in the portal this employee
     *  hasn't seen yet — a task assignment, a leave decision, a published
     *  announcement, whatever already lands in their notification bell —
     *  so it can pop a native OS notification for it. Reuses the same
     *  notifications table the web bell reads; "unseen" here means
     *  is_read=0, the exact same flag the bell uses, which is what makes
     *  this naturally cover a task assigned while the employee was fully
     *  offline: it just stays unread until they see it somewhere, web or
     *  desktop. This endpoint itself never marks anything read — only
     *  opening the web bell, or clicking a notification here (see
     *  notification_ack()), does that — so polling it is side-effect free
     *  and safe to call as often as we like. */
    public static function notifications(WP_REST_Request $request) {
        global $wpdb;
        $user_id = self::current_office_user($request);
        $n = self::table('notifications');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, type, object_type, object_id, title, body, created_at
             FROM {$n}
             WHERE user_id = %d AND is_read = 0
             ORDER BY created_at ASC
             LIMIT 50",
            $user_id
        ), ARRAY_A) ?: [];

        $items = [];
        foreach ($rows as $row) {
            $type = (string) $row['type'];
            $object_type = (string) ($row['object_type'] ?? '');
            $object_id = (int) ($row['object_id'] ?? 0);
            $items[] = [
                'id' => (int) $row['id'],
                'type' => $type,
                'objectType' => $object_type,
                'objectId' => $object_id,
                'title' => (string) $row['title'],
                'body' => (string) $row['body'],
                'createdAt' => $row['created_at'],
                'portalPath' => self::notification_portal_path($type, $object_type, $object_id),
            ];
        }

        return rest_ensure_response(['items' => $items]);
    }

    /** Called when the employee clicks a notification in the desktop app:
     *  marks it read (so the web bell's unread count stays in sync) and,
     *  if it's a brand-new task assignment, counts opening it as starting
     *  the task — the same "todo -> in_progress" transition the web
     *  portal's own "Start task" button makes. */
    public static function notification_ack(WP_REST_Request $request) {
        global $wpdb;
        $user_id = self::current_office_user($request);
        $id = (int) $request['id'];
        $n = self::table('notifications');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$n} WHERE id=%d AND user_id=%d", $id, $user_id), ARRAY_A);
        if (!$row) return self::error('not_found', 'Notification not found.', 404);

        $wpdb->update($n, ['is_read' => 1], ['id' => $id]);

        $task_accepted = false;
        if ((string) $row['object_type'] === 'task' && (int) $row['object_id'] > 0) {
            $task_accepted = self::accept_task((int) $row['object_id'], $user_id);
        }
        return rest_ensure_response(['acknowledged' => true, 'taskAccepted' => $task_accepted]);
    }

    /** Shared by notification_ack() and the explicit office/tasks/{id}/accept
     *  endpoint. Only ever moves a task the employee's own, and only out of
     *  'todo' — same restriction the web portal's employee-facing "Start
     *  task" button already enforces, just reachable from the device token
     *  instead of a logged-in cookie session. */
    private static function accept_task(int $task_id, int $user_id): bool {
        global $wpdb;
        $t = self::table('tasks');
        $task = $wpdb->get_row($wpdb->prepare("SELECT id, status FROM {$t} WHERE id=%d AND assignee_id=%d", $task_id, $user_id));
        if (!$task || $task->status !== 'todo') return false;
        $wpdb->update($t, ['status' => 'in_progress', 'updated_at' => current_time('mysql')], ['id' => $task_id]);
        return true;
    }

    /** The employee's own tasks, grouped client-side into new / in progress
     *  / completed — this is what lets Vibes HQ show a task list of its
     *  own instead of only ever popping a one-off notification. */
    public static function my_tasks(WP_REST_Request $request) {
        global $wpdb;
        $user_id = self::current_office_user($request);
        $t = self::table('tasks');
        $p = self::table('projects');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT t.id, t.task_number, t.title, t.description, t.status, t.priority,
                    t.due_date, t.client_name, p.name project_name
             FROM {$t} t LEFT JOIN {$p} p ON p.id = t.project_id
             WHERE t.assignee_id = %d
             ORDER BY FIELD(t.status,'in_progress','todo','review','done'), t.due_date ASC",
            $user_id
        ), ARRAY_A) ?: [];

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'taskNumber' => (string) ($row['task_number'] ?? ''),
                'title' => (string) $row['title'],
                'description' => (string) ($row['description'] ?? ''),
                'status' => (string) $row['status'],
                'priority' => (string) ($row['priority'] ?? ''),
                'dueDate' => $row['due_date'] ?: null,
                'clientName' => (string) ($row['client_name'] ?: ($row['project_name'] ?? '')),
            ];
        }

        return rest_ensure_response($out);
    }

    /** POST /office/tasks/{id}/accept — explicit "open/accept" action from
     *  the in-app task list (notification_ack() covers the "click the
     *  notification itself" path; this covers clicking a task card). */
    public static function accept_task_route(WP_REST_Request $request) {
        $user_id = self::current_office_user($request);
        $id = (int) $request['id'];
        $accepted = self::accept_task($id, $user_id);
        return rest_ensure_response(['accepted' => $accepted]);
    }

    // ----------------------------- cleanup -----------------------------

    public static function maybe_schedule_cleanup(): void {
        if (!wp_next_scheduled('vtp_office_cleanup')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'vtp_office_cleanup');
        }
    }

    public static function cleanup(): void {
        global $wpdb;
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::SNAPSHOT_RETENTION_DAYS * DAY_IN_SECONDS);
        $dir = self::snapshot_dir();
        $rows = $wpdb->get_results($wpdb->prepare('SELECT id, file_path FROM ' . self::table('office_snapshots') . ' WHERE captured_at < %s', $cutoff), ARRAY_A) ?: [];
        foreach ($rows as $row) {
            $path = $dir . $row['file_path'];
            if (file_exists($path)) @unlink($path);
        }
        if ($rows) {
            $ids = implode(',', array_map('intval', array_column($rows, 'id')));
            $wpdb->query('DELETE FROM ' . self::table('office_snapshots') . " WHERE id IN ({$ids})");
        }
        // Expired device tokens don't need to linger either.
        $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table('office_tokens') . ' WHERE expires_at < %s', current_time('mysql')));
    }
}
