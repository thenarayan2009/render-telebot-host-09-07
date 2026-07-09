<?php
/**
 * Database and Data Helper Layer (JSON-based)
 */

require_once __DIR__ . '/config.php';

function ensure_data_directory() {
    if (!is_dir(DATA_DIR)) {
        mkdir(DATA_DIR, 0777, true);
    }
    if (!is_dir(BACKUP_DIR)) {
        mkdir(BACKUP_DIR, 0777, true);
    }
}

function create_backup($filepath) {
    if (!file_exists($filepath)) {
        return false;
    }
    try {
        ensure_data_directory();
        $filename = basename($filepath);
        $timestamp = date('Ymd_His');
        $backup_filename = "{$filename}.{$timestamp}.backup";
        $backup_path = BACKUP_DIR . '/' . $backup_filename;
        copy($filepath, $backup_path);

        // Cleanup old backups
        $backups = glob(BACKUP_DIR . "/{$filename}.*.backup");
        if ($backups) {
            usort($backups, function($a, $b) {
                return filemtime($b) - filemtime($a); // Newest first
            });
            $old_backups = array_slice($backups, MAX_BACKUPS);
            foreach ($old_backups as $old) {
                if (file_exists($old)) {
                    unlink($old);
                }
            }
        }
        return true;
    } catch (Exception $e) {
        error_log("❌ Backup failed for {$filepath}: " . $e->getMessage());
        return false;
    }
}

function restore_latest_backup($filepath) {
    try {
        $filename = basename($filepath);
        $backups = glob(BACKUP_DIR . "/{$filename}.*.backup");
        if (!$backups) {
            return false;
        }
        usort($backups, function($a, $b) {
            return filemtime($b) - filemtime($a); // Newest first
        });
        $latest_backup = $backups[0];
        copy($latest_backup, $filepath);
        error_log("✅ Restored {$filename} from backup: " . basename($latest_backup));
        return true;
    } catch (Exception $e) {
        error_log("❌ Restore failed for {$filepath}: " . $e->getMessage());
        return false;
    }
}

function initialize_data_files() {
    ensure_data_directory();
    
    // Users Data File
    if (!file_exists(USERS_DATA_FILE)) {
        if (restore_latest_backup(USERS_DATA_FILE)) {
            error_log("✅ USER DATA RESTORED from backup!");
        } else {
            file_put_contents(USERS_DATA_FILE, json_encode(new stdClass()));
        }
    }
    
    // Bot Data File
    if (!file_exists(BOT_DATA_FILE)) {
        $initial_data = [
            'tasks' => [],
            'withdrawal_requests' => [],
            'required_channels' => [],
            'settings' => [
                'min_withdrawal' => MINIMUM_WITHDRAWAL,
                'referral_reward' => REFERRAL_REWARD,
                'default_welcome_bonus' => DEFAULT_WELCOME_BONUS,
                'referral_milestone_count' => REFERRAL_MILESTONE_COUNT,
                'referral_milestone_reward' => REFERRAL_MILESTONE_REWARD,
            ],
        ];
        file_put_contents(BOT_DATA_FILE, json_encode($initial_data, JSON_PRETTY_PRINT));
    } else {
        // Ensure required_channels key exists
        $bot_data = get_bot_data();
        if (!isset($bot_data['required_channels'])) {
            $bot_data['required_channels'] = [];
            save_bot_data($bot_data);
        }
    }
    
    // Blocked Users
    if (!file_exists(BLOCKED_USERS_FILE)) {
        file_put_contents(BLOCKED_USERS_FILE, json_encode([]));
    }
    
    // Activity Log
    if (!file_exists(ACTIVITY_LOG_FILE)) {
        file_put_contents(ACTIVITY_LOG_FILE, json_encode([]));
    }
    
    // Task Submissions
    if (!file_exists(TASK_SUBMISSIONS_FILE)) {
        file_put_contents(TASK_SUBMISSIONS_FILE, json_encode([]));
    }
}

function load_json_file($filepath, $default = []) {
    if (!file_exists($filepath)) {
        return $default;
    }
    $content = file_get_contents($filepath);
    $data = json_decode($content, true);
    return is_array($data) ? $data : $default;
}

function save_json_file($filepath, $data) {
    try {
        if (file_exists($filepath) && $filepath === USERS_DATA_FILE) {
            create_backup($filepath);
        }
        $json_data = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        file_put_contents($filepath, $json_data);
        return true;
    } catch (Exception $e) {
        error_log("❌ Save failed for {$filepath}: " . $e->getMessage());
        return false;
    }
}

// User helper functions
function get_all_users_data() {
    return load_json_file(USERS_DATA_FILE, []);
}

function get_user_data($user_id) {
    $users_data = get_all_users_data();
    return $users_data[(string)$user_id] ?? [];
}

function user_exists($user_id) {
    $users_data = get_all_users_data();
    return isset($users_data[(string)$user_id]);
}

function create_user($user_id, $first_name, $username, $referrer_id = null) {
    $users_data = get_all_users_data();
    $bot_data = get_bot_data();
    $settings = $bot_data['settings'] ?? [];
    $default_welcome_bonus = $settings['default_welcome_bonus'] ?? DEFAULT_WELCOME_BONUS;

    $user_data = [
        'id' => (int)$user_id,
        'first_name' => $first_name,
        'username' => $username,
        'balance' => 0.0,
        'total_earnings' => 0.0,
        'completed_tasks' => [],
        'referrals' => 0,
        'referred_by' => $referrer_id ? (int)$referrer_id : null,
        'joined_at' => microtime(true),
        'current_task' => null,
        'language' => 'hindi',
        'custom_settings' => [
            'referral_reward' => null,
            'milestone_count' => null,
            'milestone_reward' => null,
            'welcome_bonus' => (float)$default_welcome_bonus,
        ]
    ];
    $users_data[(string)$user_id] = $user_data;
    save_json_file(USERS_DATA_FILE, $users_data);
}

function get_user_custom_setting($user_id, $setting_key, $default_value) {
    $user_data = get_user_data($user_id);
    if (!empty($user_data) && isset($user_data['custom_settings'])) {
        $custom_value = $user_data['custom_settings'][$setting_key] ?? null;
        if ($custom_value !== null) {
            return $custom_value;
        }
    }
    return $default_value;
}

function set_user_custom_setting($user_id, $setting_key, $value) {
    $users_data = get_all_users_data();
    $user_key = (string)$user_id;
    if (isset($users_data[$user_key])) {
        if (!isset($users_data[$user_key]['custom_settings'])) {
            $users_data[$user_key]['custom_settings'] = [];
        }
        $users_data[$user_key]['custom_settings'][$setting_key] = $value;
        save_json_file(USERS_DATA_FILE, $users_data);
        return true;
    }
    return false;
}

function add_user_balance($user_id, $amount) {
    $users_data = get_all_users_data();
    $user_key = (string)$user_id;
    if (isset($users_data[$user_key])) {
        $users_data[$user_key]['balance'] = ($users_data[$user_key]['balance'] ?? 0) + $amount;
        $users_data[$user_key]['total_earnings'] = ($users_data[$user_key]['total_earnings'] ?? 0) + $amount;
        save_json_file(USERS_DATA_FILE, $users_data);
    }
}

function deduct_user_balance($user_id, $amount) {
    $users_data = get_all_users_data();
    $user_key = (string)$user_id;
    if (isset($users_data[$user_key])) {
        $current = $users_data[$user_key]['balance'] ?? 0;
        $users_data[$user_key]['balance'] = max(0, $current - $amount);
        save_json_file(USERS_DATA_FILE, $users_data);
    }
}

function add_completed_task($user_id, $task_id) {
    $users_data = get_all_users_data();
    $user_key = (string)$user_id;
    if (isset($users_data[$user_key])) {
        $completed = $users_data[$user_key]['completed_tasks'] ?? [];
        if (!in_array($task_id, $completed)) {
            $completed[] = $task_id;
            $users_data[$user_key]['completed_tasks'] = $completed;
            save_json_file(USERS_DATA_FILE, $users_data);
        }
    }
}

function increment_user_referrals($user_id) {
    $users_data = get_all_users_data();
    $user_key = (string)$user_id;
    if (isset($users_data[$user_key])) {
        $users_data[$user_key]['referrals'] = ($users_data[$user_key]['referrals'] ?? 0) + 1;
        save_json_file(USERS_DATA_FILE, $users_data);
    }
}

function set_user_current_task($user_id, $task_id) {
    $users_data = get_all_users_data();
    $user_key = (string)$user_id;
    if (isset($users_data[$user_key])) {
        $users_data[$user_key]['current_task'] = $task_id;
        save_json_file(USERS_DATA_FILE, $users_data);
    }
}

function clear_user_current_task($user_id) {
    $users_data = get_all_users_data();
    $user_key = (string)$user_id;
    if (isset($users_data[$user_key])) {
        $users_data[$user_key]['current_task'] = null;
        save_json_file(USERS_DATA_FILE, $users_data);
    }
}

// Bot data helper functions
function get_bot_data() {
    return load_json_file(BOT_DATA_FILE, [
        'tasks' => [],
        'withdrawal_requests' => [],
        'required_channels' => [],
        'settings' => []
    ]);
}

function save_bot_data($data) {
    save_json_file(BOT_DATA_FILE, $data);
}

function add_withdrawal_request($request) {
    $bot_data = get_bot_data();
    if (!isset($bot_data['withdrawal_requests'])) {
        $bot_data['withdrawal_requests'] = [];
    }
    $bot_data['withdrawal_requests'][] = $request;
    save_bot_data($bot_data);
}

function add_task($task) {
    $bot_data = get_bot_data();
    if (!isset($bot_data['tasks'])) {
        $bot_data['tasks'] = [];
    }
    $bot_data['tasks'][] = $task;
    save_bot_data($bot_data);
}

function update_withdrawal_request_status($request_id, $status) {
    $bot_data = get_bot_data();
    $requests = $bot_data['withdrawal_requests'] ?? [];
    foreach ($requests as &$req) {
        if ($req['id'] == $request_id) {
            $req['status'] = $status;
            $req['processed_at'] = microtime(true);
            break;
        }
    }
    $bot_data['withdrawal_requests'] = $requests;
    save_bot_data($bot_data);
}

// Blocked users helpers
function get_blocked_users() {
    return load_json_file(BLOCKED_USERS_FILE, []);
}

function is_user_blocked($user_id) {
    $blocked = get_blocked_users();
    return in_array((int)$user_id, $blocked);
}

function block_user($user_id) {
    $blocked = get_blocked_users();
    if (!in_array((int)$user_id, $blocked)) {
        $blocked[] = (int)$user_id;
        save_json_file(BLOCKED_USERS_FILE, $blocked);
    }
}

function unblock_user($user_id) {
    $blocked = get_blocked_users();
    $blocked = array_values(array_diff($blocked, [(int)$user_id]));
    save_json_file(BLOCKED_USERS_FILE, $blocked);
}

// Language helpers
function get_user_language($user_id) {
    $user_data = get_user_data($user_id);
    return $user_data['language'] ?? 'hindi';
}

function set_user_language($user_id, $language) {
    $users_data = get_all_users_data();
    $user_key = (string)$user_id;
    if (isset($users_data[$user_key])) {
        $users_data[$user_key]['language'] = $language;
        save_json_file(USERS_DATA_FILE, $users_data);
    }
}

// Log activities
function log_activity($user_id, $action, $data = null) {
    try {
        $logs = load_json_file(ACTIVITY_LOG_FILE, []);
        $log_entry = [
            'timestamp' => microtime(true),
            'user_id' => (int)$user_id,
            'action' => $action,
            'data' => $data ?: new stdClass(),
            'datetime' => date('Y-m-d H:i:s'),
        ];
        $logs[] = $log_entry;
        if (count($logs) > 10000) {
            $logs = array_slice($logs, -10000);
        }
        save_json_file(ACTIVITY_LOG_FILE, $logs);
        return true;
    } catch (Exception $e) {
        error_log("❌ Logging error: " . $e->getMessage());
        return false;
    }
}

// Required Channels management
function get_required_channels() {
    $bot_data = get_bot_data();
    return $bot_data['required_channels'] ?? [];
}

function add_required_channel($channel_username, $channel_name) {
    $bot_data = get_bot_data();
    if (!isset($bot_data['required_channels'])) {
        $bot_data['required_channels'] = [];
    }

    $channel_username = trim(str_replace('@', '', $channel_username));

    foreach ($bot_data['required_channels'] as $channel) {
        if (strcasecmp($channel['username'], $channel_username) === 0) {
            return [false, "Channel already exists"];
        }
    }

    $channel_data = [
        'username' => $channel_username,
        'name' => $channel_name,
        'added_at' => microtime(true),
    ];
    $bot_data['required_channels'][] = $channel_data;
    save_bot_data($bot_data);
    return [true, "Channel added successfully"];
}

function remove_required_channel($channel_username) {
    $bot_data = get_bot_data();
    $channels = $bot_data['required_channels'] ?? [];
    $initial_count = count($channels);
    
    $channels = array_values(array_filter($channels, function($ch) use ($channel_username) {
        return $ch['username'] !== $channel_username;
    }));

    if (count($channels) < $initial_count) {
        $bot_data['required_channels'] = $channels;
        save_bot_data($bot_data);
        return [true, "Channel removed successfully"];
    }
    return [false, "Channel not found"];
}

// Task Categories
function get_task_categories() {
    $bot_data = get_bot_data();
    $tasks = $bot_data['tasks'] ?? [];
    $categories = [];
    foreach ($tasks as $task) {
        if ($task['active'] ?? true) {
            $category = $task['category'] ?? 'General';
            $categories[$category] = true;
        }
    }
    $categories_list = array_keys($categories);
    sort($categories_list);
    return $categories_list;
}

function get_tasks_by_category($category, $user_id = null) {
    $bot_data = get_bot_data();
    $tasks = $bot_data['tasks'] ?? [];
    
    $completed_tasks = [];
    if ($user_id !== null) {
        $user_data = get_user_data($user_id);
        $completed_tasks = $user_data['completed_tasks'] ?? [];
    }
    
    $category_tasks = [];
    foreach ($tasks as $task) {
        $isActive = $task['active'] ?? true;
        $taskCategory = $task['category'] ?? 'General';
        if ($isActive && $taskCategory === $category) {
            $completed_count = $task['completed_count'] ?? 0;
            $quantity = $task['quantity'] ?? 999999;
            if ($completed_count < $quantity && !in_array($task['id'], $completed_tasks)) {
                $category_tasks[] = $task;
            }
        }
    }
    return $category_tasks;
}

// Persistent Admin State Management (Stateless operation support)
function get_admin_states() {
    return load_json_file(ADMIN_STATE_FILE, []);
}

function get_admin_state($admin_id = ADMIN_ID) {
    $states = get_admin_states();
    return $states[(string)$admin_id] ?? null;
}

function set_admin_state($state, $admin_id = ADMIN_ID) {
    $states = get_admin_states();
    $states[(string)$admin_id] = $state;
    save_json_file(ADMIN_STATE_FILE, $states);
}

function clear_admin_state($admin_id = ADMIN_ID) {
    $states = get_admin_states();
    unset($states[(string)$admin_id]);
    save_json_file(ADMIN_STATE_FILE, $states);
}

// Persistent Pending Referrals
function get_pending_referrals() {
    return load_json_file(PENDING_REFERRALS_FILE, []);
}

function save_pending_referrals($referrals) {
    save_json_file(PENDING_REFERRALS_FILE, $referrals);
}

// Persistent User Inputs State Management
function get_user_states() {
    return load_json_file(USER_STATE_FILE, []);
}

function get_user_state($user_id) {
    $states = get_user_states();
    return $states[(string)$user_id] ?? null;
}

function set_user_state($user_id, $state) {
    $states = get_user_states();
    $states[(string)$user_id] = $state;
    save_json_file(USER_STATE_FILE, $states);
}

function clear_user_state($user_id) {
    $states = get_user_states();
    unset($states[(string)$user_id]);
    save_json_file(USER_STATE_FILE, $states);
}