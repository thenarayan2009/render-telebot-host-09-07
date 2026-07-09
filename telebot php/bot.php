<?php
/**
 * Main Telegram Bot Entry Point & Router (supports Webhook and CLI Long Polling)
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/telegram.php';

// Initialize data files
initialize_data_files();

$telegram = new Telegram();

// Check if run via Command Line Interface (CLI)
if (php_sapi_name() === 'cli') {
    echo "🤖 Bot starting (Polling mode)...\n";
    log_activity(0, 'bot_started_polling', ['timestamp' => time()]);
    
    echo "🔄 Deleting webhook if any...\n";
    $telegram->deleteWebhook(true);
    sleep(1);

    $offset = 0;
    $last_backup_time = time();
    echo "🔄 Starting bot polling loop...\n";

    while (true) {
        try {
            // Heartbeat check and Backup scheduling
            if (time() - $last_backup_time > 3600) {
                $last_backup_time = time();
                if (file_exists(USERS_DATA_FILE)) {
                    create_backup(USERS_DATA_FILE);
                    echo "🔄 Hourly scheduled backup created: " . date('H:i:s') . "\n";
                }
            }

            $updates = $telegram->getUpdates($offset, 100, 30);
            if ($updates && is_array($updates)) {
                foreach ($updates as $update) {
                    $offset = $update['update_id'] + 1;
                    handle_update($update, $telegram);
                }
            }
        } catch (Exception $e) {
            echo "❌ Bot polling error: " . $e->getMessage() . "\n";
            log_activity(0, 'bot_polling_error', ['error' => $e->getMessage()]);
            sleep(5);
        }
        usleep(500000); // 0.5s sleep to prevent rate-limiting/CPU hogging
    }
} else {
    // Webhost Webhook/HTTP mode
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    
    if ($method === 'GET') {
        $path = $_SERVER['REQUEST_URI'] ?? '/';
        
        // Handle health checks / simple web routes
        if (strpos($path, 'ping') !== false) {
            header('Content-Type: text/plain');
            echo "Bot is alive!";
            exit;
        }
        if (strpos($path, 'health') !== false) {
            header('Content-Type: application/json');
            echo json_encode(["status" => "UP", "service" => "telegram-bot"]);
            exit;
        }
        if (strpos($path, 'alive') !== false) {
            header('Content-Type: text/plain');
            echo "UP";
            exit;
        }
        if (strpos($path, 'status') !== false) {
            header('Content-Type: application/json');
            echo json_encode([
                "status" => "online",
                "message" => "🤖 Bot is alive!",
                "timestamp" => date('Y-m-d H:i:s T'),
                "uptime" => "24/7",
                "deployment" => "stable"
            ]);
            exit;
        }

        // Render beautiful status page matching Python's Flask app
        header('Content-Type: text/html; charset=utf-8');
        ?>
        <!DOCTYPE html>
        <html>
        <head>
            <title>Telegram Task Bot</title>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <style>
                body {
                    font-family: Arial, sans-serif;
                    margin: 0;
                    padding: 20px;
                    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                    color: white;
                    text-align: center;
                    min-height: 100vh;
                    display: flex;
                    flex-direction: column;
                    justify-content: center;
                    align-items: center;
                }
                .container {
                    background: rgba(255, 255, 255, 0.1);
                    padding: 40px;
                    border-radius: 20px;
                    backdrop-filter: blur(10px);
                    box-shadow: 0 8px 32px rgba(0, 0, 0, 0.1);
                    max-width: 500px;
                }
                .status {
                    font-size: 24px;
                    margin-bottom: 20px;
                }
                .emoji {
                    font-size: 64px;
                    margin-bottom: 20px;
                }
                .info {
                    font-size: 16px;
                    opacity: 0.8;
                    line-height: 1.6;
                }
                .pulse {
                    animation: pulse 2s infinite;
                }
                @keyframes pulse {
                    0% { transform: scale(1); }
                    50% { transform: scale(1.05); }
                    100% { transform: scale(1); }
                }
            </style>
        </head>
        <body>
            <div class="container">
                <div class="emoji pulse">🤖</div>
                <div class="status">Telegram Task Bot is Running!</div>
                <div class="info">
                    <p>✅ Bot Status: Online 24/7</p>
                    <p>🕐 Server Time: <?php echo gmdate('Y-m-d H:i:s'); ?> UTC</p>
                    <p>🚀 Ready to serve users</p>
                    <p>🔄 Webhook mode active</p>
                </div>
            </div>
        </body>
        </html>
        <?php
        exit;
    } else {
        // Process Webhook Update (POST request)
        $input = file_get_contents('php://input');
        $update = json_decode($input, true);
        if ($update) {
            // Trigger auto-backup statelessly
            $bot_data = get_bot_data();
            $last_bk = $bot_data['last_backup_time'] ?? 0;
            if (time() - $last_bk > 3600) {
                create_backup(USERS_DATA_FILE);
                $bot_data['last_backup_time'] = time();
                save_bot_data($bot_data);
            }
            
            handle_update($update, $telegram);
        }
        echo "OK";
        exit;
    }
}

/**
 * Handle incoming Telegram Update
 */
function handle_update($update, Telegram $telegram) {
    if (isset($update['message'])) {
        handle_message($update['message'], $telegram);
    } elseif (isset($update['callback_query'])) {
        handle_callback_query($update['callback_query'], $telegram);
    }
}

/**
 * Check if user is administrator
 */
function is_admin($user_id) {
    return in_array((int)$user_id, ADMIN_IDS);
}

/**
 * Check user channel memberships
 */
function check_user_joined_channels($user_id, Telegram $telegram) {
    $required = get_required_channels();
    if (empty($required)) {
        return [true, [], []];
    }
    
    $not_joined = [];
    foreach ($required as $channel) {
        $username = $channel['username'];
        $member = $telegram->getChatMember($username, $user_id);
        if (!$member || in_array($member['status'] ?? '', ['left', 'kicked'])) {
            $not_joined[] = $channel;
        }
    }
    
    if (!empty($not_joined)) {
        return [false, $not_joined, $required];
    }
    return [true, [], $required];
}

/**
 * Keyboard creation helpers
 */
function get_main_keyboard($user_id) {
    $lang = get_user_language($user_id);
    return [
        'keyboard' => [
            [['text' => get_message($lang, 'btn_new_task')], ['text' => get_message($lang, 'btn_balance')]],
            [['text' => get_message($lang, 'btn_withdrawal')], ['text' => get_message($lang, 'btn_refer')]],
            [['text' => get_message($lang, 'btn_help')], ['text' => get_message($lang, 'btn_language')]]
        ],
        'resize_keyboard' => true,
        'one_time_keyboard' => false
    ];
}

function create_join_channels_keyboard($channels) {
    $inline_keyboard = [];
    foreach ($channels as $ch) {
        $inline_keyboard[] = [
            ['text' => "📢 Join " . $ch['name'], 'url' => "https://t.me/" . $ch['username']]
        ];
    }
    $inline_keyboard[] = [
        ['text' => "✅ Check Membership", 'callback_data' => "check_membership"]
    ];
    return ['inline_keyboard' => $inline_keyboard];
}

function create_category_keyboard($categories) {
    $category_icons = [
        'Download & Register' => '📥',
        'Join Telegram Channel' => '📢',
        'Follow Social Media' => '👥',
        'Referral Tasks' => '🔗',
        'General' => '🎯'
    ];
    
    $inline_keyboard = [];
    foreach ($categories as $cat) {
        $icon = $category_icons[$cat] ?? '📋';
        $inline_keyboard[] = [
            ['text' => "{$icon} {$cat}", 'callback_data' => "category_{$cat}"]
        ];
    }
    return ['inline_keyboard' => $inline_keyboard];
}

/**
 * Handles normal text or photo messages
 */
function handle_message($message, Telegram $telegram) {
    $user_id = $message['from']['id'] ?? null;
    if (!$user_id) return;
    
    $chat_id = $message['chat']['id'];
    $first_name = $message['from']['first_name'] ?? 'User';
    $username = $message['from']['username'] ?? '';
    
    // 1. Blocked User verification
    if (is_user_blocked($user_id)) {
        $telegram->sendMessage($chat_id, "🚫 आप इस बॉट का उपयोग नहीं कर सकते / You are blocked from using this bot");
        return;
    }

    $text = trim($message['text'] ?? '');

    // 2. Admin Intercept state input
    if (is_admin($user_id)) {
        $state = get_admin_state($user_id);
        if ($state) {
            handle_admin_state_input($message, $state, $telegram);
            return;
        }
    }

    // 3. User Intercept next step input state
    $user_state = get_user_state($user_id);
    if ($user_state) {
        handle_user_state_input($message, $user_state, $telegram);
        return;
    }

    // 4. Command Router
    if ($text === '/start' || strpos($text, '/start') === 0) {
        handle_start_command($message, $telegram);
        return;
    }
    
    if ($text === '/admin') {
        handle_admin_panel_command($message, $telegram);
        return;
    }

    // Check language of user to verify commands
    $lang = user_exists($user_id) ? get_user_language($user_id) : 'hindi';

    if ($text === get_message($lang, 'btn_new_task') || $text === '/newtask' || $text === '🎯 All Tasks') {
        handle_tasks_command($message, $telegram);
        return;
    }

    if ($text === get_message($lang, 'btn_balance') || $text === '/balance') {
        handle_balance_command($message, $telegram);
        return;
    }

    if ($text === get_message($lang, 'btn_withdrawal') || $text === '/withdrawal') {
        handle_withdrawal_command($message, $telegram);
        return;
    }

    if ($text === get_message($lang, 'btn_refer') || $text === '/refer') {
        handle_refer_command($message, $telegram);
        return;
    }

    if ($text === get_message($lang, 'btn_help') || $text === '/help') {
        handle_help_command($message, $telegram);
        return;
    }

    if ($text === get_message($lang, 'btn_language') || strpos($text, '🌐') === 0) {
        handle_language_command($message, $telegram);
        return;
    }

    // Handle photo screenshot uploads
    if (isset($message['photo'])) {
        handle_photo_screenshot($message, $telegram);
        return;
    }

    // Fallback unknown input
    if ($text !== '') {
        log_activity($user_id, 'unknown_command', ['text' => substr($text, 0, 50)]);
        $telegram->sendMessage($chat_id, "📋 मेनू के लिए /start दबाएं या नीचे दिए गए बटन का उपयोग करें\nPress /start for menu or use the buttons below");
    }
}

/**
 * Handle /start command & Referral entry
 */
function handle_start_command($message, Telegram $telegram) {
    $user_id = $message['from']['id'];
    $chat_id = $message['chat']['id'];
    $first_name = $message['from']['first_name'] ?? 'User';
    $username = $message['from']['username'] ?? '';
    
    // Extract referral payload if any e.g. /start 123456
    $referrer_id = null;
    $parts = explode(' ', trim($message['text']));
    if (count($parts) > 1 && !user_exists($user_id)) {
        $payload = (int)$parts[1];
        if (user_exists($payload) && $payload != $user_id) {
            $referrer_id = $payload;
            $pending = get_pending_referrals();
            $pending[(string)$user_id] = $referrer_id;
            save_pending_referrals($pending);
        }
    }

    // Verify channel joins first
    list($joined, $not_joined_channels, $all_channels) = check_user_joined_channels($user_id, $telegram);
    if (!$joined) {
        $lang = user_exists($user_id) ? get_user_language($user_id) : 'hindi';
        
        if ($lang === 'hindi') {
            $msg = "📢 **चैनल Join करें**\n\nबॉट का उपयोग करने के लिए पहले नीचे दिए गए चैनल्स को join करें:\n\n";
        } else {
            $msg = "📢 **Join Channels Required**\n\nTo use this bot, please join the following channels:\n\n";
        }

        foreach ($not_joined_channels as $i => $ch) {
            $num = $i + 1;
            $msg .= "{$num}. {$ch['name']} (@{$ch['username']})\n";
        }

        if ($lang === 'hindi') {
            $msg .= "\n✅ सभी चैनल्स join करने के बाद 'Check Membership' बटन दबाएं";
        } else {
            $msg .= "\n✅ After joining all channels, click 'Check Membership'";
        }

        $keyboard = create_join_channels_keyboard($not_joined_channels);
        $telegram->sendMessage($chat_id, $msg, [
            'reply_markup' => json_encode($keyboard),
            'parse_mode' => 'Markdown'
        ]);
        return;
    }

    // Welcome user, create them if they do not exist
    if (!user_exists($user_id)) {
        $bot_data = get_bot_data();
        $settings = $bot_data['settings'] ?? [];
        $welcome_bonus = $settings['default_welcome_bonus'] ?? DEFAULT_WELCOME_BONUS;

        create_user($user_id, $first_name, $username, null);
        add_user_balance($user_id, $welcome_bonus);
        log_activity($user_id, 'user_registered', ['referrer' => null]);
    }

    $lang = get_user_language($user_id);
    $keyboard = get_main_keyboard($user_id);

    $bot_data = get_bot_data();
    $settings = $bot_data['settings'] ?? [];
    $min_withdrawal = $settings['min_withdrawal'] ?? MINIMUM_WITHDRAWAL;
    $referral_reward = $settings['referral_reward'] ?? REFERRAL_REWARD;
    $welcome_bonus = $settings['default_welcome_bonus'] ?? DEFAULT_WELCOME_BONUS;

    $welcome_msg = get_message($lang, 'welcome', [
        'min_withdrawal' => $min_withdrawal,
        'referral_reward' => $referral_reward,
        'welcome_bonus' => $welcome_bonus
    ]);

    $telegram->sendMessage($chat_id, $welcome_msg, [
        'reply_markup' => json_encode($keyboard)
    ]);
    log_activity($user_id, 'start_command');
}

/**
 * Handle /admin panel command
 */
function handle_admin_panel_command($message, Telegram $telegram) {
    $user_id = $message['from']['id'];
    $chat_id = $message['chat']['id'];
    if (!is_admin($user_id)) return;

    $keyboard = get_admin_keyboard();
    $admin_msg = get_admin_panel_text();

    $telegram->sendMessage($chat_id, $admin_msg, [
        'reply_markup' => json_encode($keyboard),
        'parse_mode' => 'Markdown'
    ]);
}

function get_admin_keyboard() {
    return [
        'inline_keyboard' => [
            [
                ['text' => '💸 Withdrawal Requests', 'callback_data' => 'admin_withdrawals'],
                ['text' => '🎯 Manage Tasks', 'callback_data' => 'admin_tasks']
            ],
            [
                ['text' => '📊 User Statistics', 'callback_data' => 'admin_stats'],
                ['text' => '💰 Adjust Balance', 'callback_data' => 'admin_adjust_balance']
            ],
            [
                ['text' => '🚫 Block/Unblock User', 'callback_data' => 'admin_block_user'],
                ['text' => '📨 Message Center', 'callback_data' => 'admin_message_center']
            ],
            [
                ['text' => '🔗 Referral Settings', 'callback_data' => 'admin_referral_settings'],
                ['text' => '⚙️ Bot Settings', 'callback_data' => 'admin_global_settings']
            ],
            [
                ['text' => '📢 Manage Channels', 'callback_data' => 'admin_channels']
            ],
            [
                ['text' => '🔄 Refresh Panel', 'callback_data' => 'admin_refresh']
            ]
        ]
    ];
}

function get_admin_panel_text() {
    return "🔧 **Admin Panel**\n\nSelect an option:\n\n" .
           "💸 Withdrawal Requests - Manage user withdrawals\n" .
           "🎯 Manage Tasks - Add/Edit tasks\n" .
           "📊 User Statistics - View all user stats\n" .
           "💰 Adjust Balance - Add/deduct user balance\n" .
           "🚫 Block/Unblock - Block or unblock users\n" .
           "📨 Message Center - Broadcast messages\n" .
           "🔗 Referral Settings - Per-user referral settings\n" .
           "⚙️ Bot Settings - Global bot settings\n" .
           "📢 Manage Channels - Add/Remove required channels\n" .
           "🔄 Refresh Panel - Refresh this panel";
}

/**
 * Handle user tasks command
 */
function handle_tasks_command($message, Telegram $telegram) {
    $user_id = $message['from']['id'];
    $chat_id = $message['chat']['id'];
    $lang = get_user_language($user_id);

    list($joined, $not_joined_channels, $all_channels) = check_user_joined_channels($user_id, $telegram);
    if (!$joined) {
        $msg = ($lang === 'hindi') ? "📢 बॉट का उपयोग करने के लिए पहले सभी चैनल्स join करें:\n\n" : "📢 Please join all required channels first:\n\n";
        foreach ($not_joined_channels as $i => $ch) {
            $num = $i + 1;
            $msg .= "{$num}. {$ch['name']} (@{$ch['username']})\n";
        }
        $keyboard = create_join_channels_keyboard($not_joined_channels);
        $telegram->sendMessage($chat_id, $msg, [
            'reply_markup' => json_encode($keyboard)
        ]);
        return;
    }

    $categories = get_task_categories();
    if (empty($categories)) {
        $telegram->sendMessage($chat_id, get_message($lang, 'no_tasks'));
        return;
    }

    $msg = get_message($lang, 'select_category');
    $keyboard = create_category_keyboard($categories);
    $telegram->sendMessage($chat_id, $msg, [
        'reply_markup' => json_encode($keyboard),
        'parse_mode' => 'Markdown'
    ]);
    log_activity($user_id, 'tasks_categories_viewed', ['categories' => count($categories)]);
}

/**
 * Handle user balance command
 */
function handle_balance_command($message, Telegram $telegram) {
    $user_id = $message['from']['id'];
    $chat_id = $message['chat']['id'];
    $lang = get_user_language($user_id);

    list($joined, $not_joined_channels, $all_channels) = check_user_joined_channels($user_id, $telegram);
    if (!$joined) {
        $msg = ($lang === 'hindi') ? "📢 बॉट का उपयोग करने के लिए पहले सभी चैनल्स join करें:\n\n" : "📢 Please join all required channels first:\n\n";
        foreach ($not_joined_channels as $i => $ch) {
            $num = $i + 1;
            $msg .= "{$num}. {$ch['name']} (@{$ch['username']})\n";
        }
        $keyboard = create_join_channels_keyboard($not_joined_channels);
        $telegram->sendMessage($chat_id, $msg, [
            'reply_markup' => json_encode($keyboard)
        ]);
        return;
    }

    $user_data = get_user_data($user_id);
    if (empty($user_data)) return;

    $balance = $user_data['balance'] ?? 0;
    $total_earnings = $user_data['total_earnings'] ?? 0;
    $completed = count($user_data['completed_tasks'] ?? []);
    $referrals = $user_data['referrals'] ?? 0;

    $balance_msg = get_message($lang, 'balance_info', [
        'balance' => $balance,
        'total_earnings' => $total_earnings,
        'completed_tasks' => $completed,
        'referrals' => $referrals
    ]);

    $telegram->sendMessage($chat_id, $balance_msg);
    log_activity($user_id, 'balance_checked', ['balance' => $balance]);
}

/**
 * Handle user withdrawal command
 */
function handle_withdrawal_command($message, Telegram $telegram) {
    $user_id = $message['from']['id'];
    $chat_id = $message['chat']['id'];
    $lang = get_user_language($user_id);

    list($joined, $not_joined_channels, $all_channels) = check_user_joined_channels($user_id, $telegram);
    if (!$joined) {
        $msg = ($lang === 'hindi') ? "📢 बॉट का उपयोग करने के लिए पहले सभी चैनल्स join करें:\n\n" : "📢 Please join all required channels first:\n\n";
        foreach ($not_joined_channels as $i => $ch) {
            $num = $i + 1;
            $msg .= "{$num}. {$ch['name']} (@{$ch['username']})\n";
        }
        $keyboard = create_join_channels_keyboard($not_joined_channels);
        $telegram->sendMessage($chat_id, $msg, [
            'reply_markup' => json_encode($keyboard)
        ]);
        return;
    }

    $user_data = get_user_data($user_id);
    if (empty($user_data)) return;

    $bot_data = get_bot_data();
    $settings = $bot_data['settings'] ?? [];
    $min_withdrawal = $settings['min_withdrawal'] ?? MINIMUM_WITHDRAWAL;
    $balance = $user_data['balance'] ?? 0;

    if ($balance < $min_withdrawal) {
        $telegram->sendMessage($chat_id, get_message($lang, 'insufficient_balance', [
            'balance' => $balance,
            'min_withdrawal' => $min_withdrawal
        ]));
        return;
    }

    $telegram->sendMessage($chat_id, get_message($lang, 'enter_upi'));
    set_user_state($user_id, [
        'action' => 'enter_upi',
        'balance' => $balance
    ]);
    log_activity($user_id, 'withdrawal_initiated', ['balance' => $balance]);
}

/**
 * Handle user refer command
 */
function handle_refer_command($message, Telegram $telegram) {
    $user_id = $message['from']['id'];
    $chat_id = $message['chat']['id'];
    $lang = get_user_language($user_id);

    list($joined, $not_joined_channels, $all_channels) = check_user_joined_channels($user_id, $telegram);
    if (!$joined) {
        $msg = ($lang === 'hindi') ? "📢 बॉट का उपयोग करने के लिए पहले सभी चैनल्स join करें:\n\n" : "📢 Please join all required channels first:\n\n";
        foreach ($not_joined_channels as $i => $ch) {
            $num = $i + 1;
            $msg .= "{$num}. {$ch['name']} (@{$ch['username']})\n";
        }
        $keyboard = create_join_channels_keyboard($not_joined_channels);
        $telegram->sendMessage($chat_id, $msg, [
            'reply_markup' => json_encode($keyboard)
        ]);
        return;
    }

    $bot_data = get_bot_data();
    $settings = $bot_data['settings'] ?? [];
    $bot_username = $settings['bot_username'] ?? BOT_USERNAME;

    $referral_reward = get_user_custom_setting($user_id, 'referral_reward', $settings['referral_reward'] ?? REFERRAL_REWARD);
    $milestone_count = get_user_custom_setting($user_id, 'milestone_count', $settings['referral_milestone_count'] ?? REFERRAL_MILESTONE_COUNT);
    $milestone_reward = get_user_custom_setting($user_id, 'milestone_reward', $settings['referral_milestone_reward'] ?? REFERRAL_MILESTONE_REWARD);

    $referral_link = "https://t.me/{$bot_username}?start={$user_id}";
    $user_data = get_user_data($user_id);
    $referrals_count = $user_data['referrals'] ?? 0;
    $referral_earnings = $referrals_count * $referral_reward;

    $refer_message = get_message($lang, 'referral_info', [
        'referral_link' => $referral_link,
        'referrals_count' => $referrals_count,
        'referral_earnings' => $referral_earnings,
        'referral_reward' => $referral_reward,
        'milestone_count' => $milestone_count,
        'milestone_reward' => $milestone_reward
    ]);

    $telegram->sendMessage($chat_id, $refer_message);
    log_activity($user_id, 'referral_link_accessed', ['referrals_count' => $referrals_count]);
}

/**
 * Handle user help command
 */
function handle_help_command($message, Telegram $telegram) {
    $user_id = $message['from']['id'];
    $chat_id = $message['chat']['id'];
    $lang = get_user_language($user_id);

    $bot_data = get_bot_data();
    $settings = $bot_data['settings'] ?? [];
    $min_withdrawal = $settings['min_withdrawal'] ?? MINIMUM_WITHDRAWAL;

    $help_msg = get_message($lang, 'help', ['min_withdrawal' => $min_withdrawal]);
    $telegram->sendMessage($chat_id, $help_msg);
    log_activity($user_id, 'help_accessed');
}

/**
 * Handle user language keyboard command
 */
function handle_language_command($message, Telegram $telegram) {
    $user_id = $message['from']['id'];
    $chat_id = $message['chat']['id'];
    $lang = get_user_language($user_id);

    $keyboard = [
        'inline_keyboard' => [
            [
                ['text' => '🇮🇳 हिंदी', 'callback_data' => 'lang_hindi'],
                ['text' => '🇬🇧 English', 'callback_data' => 'lang_english']
            ]
        ]
    ];

    $telegram->sendMessage($chat_id, get_message($lang, 'select_language'), [
        'reply_markup' => json_encode($keyboard)
    ]);
}

/**
 * Handle photo screenshot submissions
 */
function handle_photo_screenshot($message, Telegram $telegram) {
    $user_id = $message['from']['id'];
    $chat_id = $message['chat']['id'];
    $lang = get_user_language($user_id);

    $user_data = get_user_data($user_id);
    if (empty($user_data)) return;

    $current_task_id = $user_data['current_task'] ?? null;
    if (!$current_task_id) {
        $telegram->sendMessage($chat_id, get_message($lang, 'no_active_task'));
        return;
    }

    $bot_data = get_bot_data();
    $tasks = $bot_data['tasks'] ?? [];
    
    $current_task = null;
    foreach ($tasks as $task) {
        if ($task['id'] == $current_task_id) {
            $current_task = $task;
            break;
        }
    }

    if (!$current_task) {
        $telegram->sendMessage($chat_id, "❌ कार्य नहीं मिला / Task not found");
        return;
    }

    // Check if task completed already
    $completed = $user_data['completed_tasks'] ?? [];
    if (in_array($current_task_id, $completed)) {
        $telegram->sendMessage($chat_id, "✅ यह कार्य पहले से पूरा है\n❌ एक कार्य केवल एक बार ही किया जा सकता है");
        clear_user_current_task($user_id);
        return;
    }

    // Submission verification setup for admins
    $file_id = end($message['photo'])['file_id'];
    
    $admin_caption = "📸 **स्क्रीनशॉट सत्यापन / Screenshot Verification**\n\n" .
                     "👤 **User Details:**\n" .
                     "• ID: {$user_id}\n" .
                     "• Name: " . ($message['from']['first_name'] ?? 'N/A') . "\n" .
                     "• Username: @" . ($message['from']['username'] ?? 'N/A') . "\n\n" .
                     "🎯 **Task Details:**\n" .
                     "• Title: {$current_task['title']}\n" .
                     "• Reward: ₹{$current_task['reward']}\n" .
                     "• Task ID: {$current_task_id}\n\n" .
                     "🕐 Submitted: " . date('Y-m-d H:i:s');

    $keyboard = [
        'inline_keyboard' => [
            [
                ['text' => '✅ Approve', 'callback_data' => "approve_{$user_id}_{$current_task_id}"],
                ['text' => '❌ Reject', 'callback_data' => "reject_{$user_id}_{$current_task_id}"]
            ],
            [
                ['text' => '🚫 Block User', 'callback_data' => "block_{$user_id}"]
            ]
        ]
    ];

    // Send photo to primary admin
    $telegram->sendPhoto(ADMIN_ID, $file_id, [
        'caption' => $admin_caption,
        'parse_mode' => 'Markdown',
        'reply_markup' => json_encode($keyboard)
    ]);

    $telegram->sendMessage($chat_id, get_message($lang, 'screenshot_submitted'));
    log_activity($user_id, 'screenshot_submitted', ['task_id' => $current_task_id]);
}

/**
 * Handle user states input (UPI entry, etc.)
 */
function handle_user_state_input($message, $state, Telegram $telegram) {
    $user_id = $message['from']['id'];
    $chat_id = $message['chat']['id'];
    $lang = get_user_language($user_id);

    if ($state['action'] === 'enter_upi') {
        $upi_id = trim($message['text'] ?? '');
        if (strpos($upi_id, '@') === false || strlen($upi_id) < 10) {
            $telegram->sendMessage($chat_id, get_message($lang, 'invalid_format'));
            return;
        }

        $balance = $state['balance'];
        
        $request_id = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );

        $withdrawal_request = [
            'id' => $request_id,
            'user_id' => $user_id,
            'amount' => $balance,
            'upi_id' => $upi_id,
            'timestamp' => microtime(true),
            'status' => 'pending'
        ];

        add_withdrawal_request($withdrawal_request);
        deduct_user_balance($user_id, $balance);
        clear_user_state($user_id);

        $telegram->sendMessage($chat_id, get_message($lang, 'withdrawal_submitted', [
            'amount' => $balance,
            'upi_id' => $upi_id
        ]));

        // Notify Admin
        $admin_message = "💸 नया निकासी अनुरोध\n\n" .
                         "👤 User ID: {$user_id}\n" .
                         "💰 Amount: ₹{$balance}\n" .
                         "💳 UPI ID: {$upi_id}\n" .
                         "🕐 Time: " . date('Y-m-d H:i:s') . "\n\n" .
                         "Request ID: {$request_id}";
        
        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '✅ Approve Payment', 'callback_data' => "approve_withdrawal_{$request_id}"],
                    ['text' => '❌ Reject & Refund', 'callback_data' => "reject_withdrawal_{$request_id}"]
                ]
            ]
        ];

        $telegram->sendMessage(ADMIN_ID, $admin_message, [
            'reply_markup' => json_encode($keyboard)
        ]);

        log_activity($user_id, 'withdrawal_requested', [
            'amount' => $balance,
            'upi_id' => $upi_id,
            'request_id' => $request_id
        ]);
    }
}

/**
 * Handle admin state inputs
 */
function handle_admin_state_input($message, $state, Telegram $telegram) {
    $admin_id = $message['from']['id'];
    $chat_id = $message['chat']['id'];
    $action = $state['action'];
    $text = trim($message['text'] ?? '');

    if ($action === 'search_user') {
        $target_id = (int)$text;
        if (user_exists($target_id)) {
            clear_admin_state($admin_id);
            // Delete prompt and target message
            $telegram->deleteMessage($chat_id, $message['message_id']);
            show_user_details($chat_id, $state['message_id'], $target_id, $telegram);
        } else {
            $telegram->sendMessage($admin_id, "❌ User ID {$target_id} not found");
            clear_admin_state($admin_id);
        }
    }
    
    elseif ($action === 'set_ref_reward') {
        $target_id = $state['user_id'];
        clear_admin_state($admin_id);
        if (strtolower($text) === 'default') {
            set_user_custom_setting($target_id, 'referral_reward', null);
            $telegram->sendMessage($admin_id, "✅ User {$target_id} का Referral Reward default पर set हो गया");
        } else {
            $amount = (float)$text;
            set_user_custom_setting($target_id, 'referral_reward', $amount);
            $telegram->sendMessage($admin_id, "✅ User {$target_id} का Referral Reward ₹{$amount} set हो गया");
        }
        log_activity($admin_id, 'admin_set_referral_reward', [
            'user_id' => $target_id,
            'amount' => strtolower($text) === 'default' ? 'default' : (float)$text
        ]);
    }

    elseif ($action === 'set_milestone_count') {
        $target_id = $state['user_id'];
        clear_admin_state($admin_id);
        if (strtolower($text) === 'default') {
            set_user_custom_setting($target_id, 'milestone_count', null);
            $telegram->sendMessage($admin_id, "✅ User {$target_id} का Milestone Count default पर set हो गया");
        } else {
            $count = (int)$text;
            set_user_custom_setting($target_id, 'milestone_count', $count);
            $telegram->sendMessage($admin_id, "✅ User {$target_id} का Milestone Count {$count} set हो गया");
        }
        log_activity($admin_id, 'admin_set_milestone_count', [
            'user_id' => $target_id,
            'count' => strtolower($text) === 'default' ? 'default' : (int)$text
        ]);
    }

    elseif ($action === 'set_milestone_reward') {
        $target_id = $state['user_id'];
        clear_admin_state($admin_id);
        if (strtolower($text) === 'default') {
            set_user_custom_setting($target_id, 'milestone_reward', null);
            $telegram->sendMessage($admin_id, "✅ User {$target_id} का Milestone Reward default पर set हो गया");
        } else {
            $amount = (float)$text;
            set_user_custom_setting($target_id, 'milestone_reward', $amount);
            $telegram->sendMessage($admin_id, "✅ User {$target_id} का Milestone Reward ₹{$amount} set हो गया");
        }
        log_activity($admin_id, 'admin_set_milestone_reward', [
            'user_id' => $target_id,
            'amount' => strtolower($text) === 'default' ? 'default' : (float)$text
        ]);
    }

    elseif ($action === 'set_welcome_bonus') {
        $target_id = $state['user_id'];
        clear_admin_state($admin_id);
        if (strtolower($text) === 'default') {
            set_user_custom_setting($target_id, 'welcome_bonus', null);
            $telegram->sendMessage($admin_id, "✅ User {$target_id} का Welcome Bonus default पर set हो गया");
        } else {
            $amount = (float)$text;
            set_user_custom_setting($target_id, 'welcome_bonus', $amount);
            $telegram->sendMessage($admin_id, "✅ User {$target_id} का Welcome Bonus ₹{$amount} set हो गया");
        }
        log_activity($admin_id, 'admin_set_welcome_bonus', [
            'user_id' => $target_id,
            'amount' => strtolower($text) === 'default' ? 'default' : (float)$text
        ]);
    }

    elseif ($action === 'add_balance') {
        $target_id = $state['user_id'];
        clear_admin_state($admin_id);
        $amount = (float)$text;
        add_user_balance($target_id, $amount);
        $telegram->sendMessage($admin_id, "✅ User {$target_id} के balance में ₹{$amount} add हो गया");
        log_activity($admin_id, 'admin_add_balance', ['user_id' => $target_id, 'amount' => $amount]);
    }

    elseif ($action === 'deduct_balance') {
        $target_id = $state['user_id'];
        clear_admin_state($admin_id);
        $amount = (float)$text;
        deduct_user_balance($target_id, $amount);
        $telegram->sendMessage($admin_id, "✅ User {$target_id} के balance से ₹{$amount} deduct हो गया");
        log_activity($admin_id, 'admin_deduct_balance', ['user_id' => $target_id, 'amount' => $amount]);
    }

    elseif ($action === 'search_user_for_referral') {
        $target_id = (int)$text;
        clear_admin_state($admin_id);
        if (user_exists($target_id)) {
            $telegram->deleteMessage($chat_id, $message['message_id']);
            show_user_edit_options($chat_id, $state['message_id'], $target_id, $telegram);
        } else {
            $telegram->sendMessage($admin_id, "❌ User ID {$target_id} not found");
        }
    }

    elseif ($action === 'search_user_for_balance') {
        $target_id = (int)$text;
        clear_admin_state($admin_id);
        if (user_exists($target_id)) {
            $telegram->deleteMessage($chat_id, $message['message_id']);
            $user_data = get_user_data($target_id);

            $keyboard = [
                'inline_keyboard' => [
                    [
                        ['text' => '➕ Add Balance', 'callback_data' => "admin_add_balance_{$target_id}"],
                        ['text' => '➖ Deduct Balance', 'callback_data' => "admin_deduct_balance_{$target_id}"]
                    ],
                    [['text' => '🔙 Back', 'callback_data' => 'admin_refresh']]
                ]
            ];

            $msg = "💰 **Adjust Balance**\n\nUser ID: `{$target_id}`\nName: {$user_data['first_name']}\nCurrent Balance: ₹" . ($user_data['balance'] ?? 0) . "\n\nChoose action:";
            $telegram->editMessageText($chat_id, $state['message_id'], $msg, [
                'reply_markup' => json_encode($keyboard),
                'parse_mode' => 'Markdown'
            ]);
        } else {
            $telegram->sendMessage($admin_id, "❌ User ID {$target_id} not found");
        }
    }

    elseif ($action === 'search_user_for_block') {
        $target_id = (int)$text;
        clear_admin_state($admin_id);
        if (user_exists($target_id)) {
            $telegram->deleteMessage($chat_id, $message['message_id']);
            $user_data = get_user_data($target_id);
            $is_blocked = is_user_blocked($target_id);

            $action_btn = $is_blocked ? 
                ['text' => '✅ Unblock User', 'callback_data' => "admin_unblock_{$target_id}"] : 
                ['text' => '🚫 Block User', 'callback_data' => "admin_block_{$target_id}"];

            $keyboard = [
                'inline_keyboard' => [
                    [$action_btn],
                    [['text' => '🔙 Back', 'callback_data' => 'admin_refresh']]
                ]
            ];

            $status = $is_blocked ? "🚫 Blocked" : "✅ Active";
            $msg = "🚫 **Block/Unblock User**\n\nUser ID: `{$target_id}`\nName: {$user_data['first_name']}\nStatus: {$status}\n\nChoose action:";
            $telegram->editMessageText($chat_id, $state['message_id'], $msg, [
                'reply_markup' => json_encode($keyboard),
                'parse_mode' => 'Markdown'
            ]);
        } else {
            $telegram->sendMessage($admin_id, "❌ User ID {$target_id} not found");
        }
    }

    elseif ($action === 'edit_global_min_withdrawal') {
        clear_admin_state($admin_id);
        $amount = (float)$text;
        $bot_data = get_bot_data();
        $bot_data['settings']['min_withdrawal'] = $amount;
        save_bot_data($bot_data);

        $telegram->sendMessage($admin_id, "✅ सभी users के लिए Minimum Withdrawal ₹{$amount} set हो गया!\n\nअब सभी नए withdrawals के लिए यह limit apply होगी।");
        log_activity($admin_id, 'admin_edit_global_min_withdrawal', ['amount' => $amount]);
    }

    elseif ($action === 'edit_global_ref_reward') {
        clear_admin_state($admin_id);
        $amount = (float)$text;
        $bot_data = get_bot_data();
        $bot_data['settings']['referral_reward'] = $amount;
        save_bot_data($bot_data);

        $telegram->sendMessage($admin_id, "✅ सभी users के लिए Referral Reward ₹{$amount} set हो गया!\n\nअब हर नए referral पर यह amount मिलेगा (जिन users के custom settings नहीं हैं)।");
        
        $msg_text = "🔔 **Referral Reward Updated!**\n\n💰 New reward: ₹{$amount} per referral\n\n🔗 Share your link: /refer";
        broadcast_notification($msg_text, $telegram);
        log_activity($admin_id, 'admin_edit_global_ref_reward', ['amount' => $amount]);
    }

    elseif ($action === 'edit_global_milestone_count') {
        clear_admin_state($admin_id);
        $count = (int)$text;
        $bot_data = get_bot_data();
        $bot_data['settings']['referral_milestone_count'] = $count;
        save_bot_data($bot_data);

        $telegram->sendMessage($admin_id, "✅ सभी users के लिए Milestone Count {$count} set हो गया!\n\nअब हर {$count} referrals पर milestone bonus मिलेगा।");
        
        $msg_text = "🔔 **Milestone Updated!**\n\n🎯 New milestone: Every {$count} referrals\n\n🔗 Check progress: /refer";
        broadcast_notification($msg_text, $telegram);
        log_activity($admin_id, 'admin_edit_global_milestone_count', ['count' => $count]);
    }

    elseif ($action === 'edit_global_milestone_reward') {
        clear_admin_state($admin_id);
        $amount = (float)$text;
        $bot_data = get_bot_data();
        $bot_data['settings']['referral_milestone_reward'] = $amount;
        save_bot_data($bot_data);

        $telegram->sendMessage($admin_id, "✅ सभी users के लिए Milestone Reward ₹{$amount} set हो गया!\n\nअब milestone complete होने पर यह bonus मिलेगा।");
        
        $msg_text = "🔔 **Milestone Reward Updated!**\n\n🏆 New bonus: ₹{$amount}\n\n🔗 Start referring: /refer";
        broadcast_notification($msg_text, $telegram);
        log_activity($admin_id, 'admin_edit_global_milestone_reward', ['amount' => $amount]);
    }

    elseif ($action === 'edit_global_welcome_bonus') {
        clear_admin_state($admin_id);
        $amount = (float)$text;
        $bot_data = get_bot_data();
        $bot_data['settings']['default_welcome_bonus'] = $amount;
        save_bot_data($bot_data);

        $telegram->sendMessage($admin_id, "✅ सभी users के लिए Welcome Bonus ₹{$amount} set हो गया!\n\nअब हर नए user को यह welcome bonus मिलेगा।");
        
        $msg_text = "🔔 **Welcome Bonus Updated!**\n\n🎁 New users get ₹{$amount} bonus!\n\n🔗 Share your link: /refer";
        broadcast_notification($msg_text, $telegram);
        log_activity($admin_id, 'admin_edit_global_welcome_bonus', ['amount' => $amount]);
    }

    elseif ($action === 'msg_single_get_user') {
        $target_id = (int)$text;
        $telegram->deleteMessage($chat_id, $message['message_id']);
        if (user_exists($target_id)) {
            $user_data = get_user_data($target_id);
            $telegram->sendMessage($admin_id, "✅ User मिल गया!\n\n👤 ID: {$target_id}\n📝 Name: {$user_data['first_name']}\n\nअब वह message type करें जो इस user को भेजना है:");
            set_admin_state([
                'action' => 'msg_single_send',
                'user_id' => $target_id
            ], $admin_id);
        } else {
            $telegram->sendMessage($admin_id, "❌ User ID {$target_id} not found. कृपया सही User ID enter करें।");
            clear_admin_state($admin_id);
        }
    }

    elseif ($action === 'msg_single_send') {
        $target_id = $state['user_id'];
        clear_admin_state($admin_id);
        try {
            $telegram->sendMessage($target_id, "📩 **Message from Admin**\n\n{$text}", ['parse_mode' => 'Markdown']);
            $telegram->sendMessage($admin_id, "✅ Message successfully sent!\n\n👤 User ID: {$target_id}\n📝 Message: {$text}");
            log_activity($admin_id, 'admin_message_single', ['user_id' => $target_id, 'message' => substr($text, 0, 100)]);
        } catch (Exception $e) {
            $telegram->sendMessage($admin_id, "❌ Message send करने में error आई:\n" . $e->getMessage());
        }
    }

    elseif ($action === 'msg_broadcast_get_message') {
        $telegram->deleteMessage($chat_id, $message['message_id']);
        clear_admin_state($admin_id);
        
        $users = get_all_users_data();
        $total = count($users);
        $telegram->sendMessage($admin_id, "📢 Broadcast शुरू हो रहा है...\n\n👥 Total Users: {$total}\n📝 Message: {$text}\n\n⏳ कृपया थोड़ा wait करें...");

        list($success, $failed, $blocked) = broadcast_notification("📢 **Broadcast Message**\n\n{$text}", $telegram);

        $summary = "✅ **Broadcast Complete!**\n\n📊 Statistics:\n• Total Users: {$total}\n• ✅ Sent Successfully: {$success}\n• ❌ Failed: {$failed}\n• 🚫 Blocked Users: {$blocked}\n\n📝 Message: " . substr($text, 0, 100);
        $telegram->sendMessage($admin_id, $summary);
        log_activity($admin_id, 'admin_broadcast', [
            'total_users' => $total,
            'success' => $success,
            'failed' => $failed,
            'blocked' => $blocked,
            'message' => substr($text, 0, 100)
        ]);
    }

    // Task addition steps
    elseif ($action === 'task_add_title') {
        $telegram->deleteMessage($chat_id, $message['message_id']);
        $telegram->sendMessage($admin_id, "📄 अब Task का Description enter करें:");
        set_admin_state([
            'action' => 'task_add_desc',
            'task_data' => ['title' => $text]
        ], $admin_id);
    }

    elseif ($action === 'task_add_desc') {
        $telegram->deleteMessage($chat_id, $message['message_id']);
        $telegram->sendMessage($admin_id, "🔗 अब Task का Link enter करें:");
        $task_data = $state['task_data'];
        $task_data['description'] = $text;
        set_admin_state([
            'action' => 'task_add_link',
            'task_data' => $task_data
        ], $admin_id);
    }

    elseif ($action === 'task_add_link') {
        $telegram->deleteMessage($chat_id, $message['message_id']);
        $telegram->sendMessage($admin_id, "💰 अब Task का Reward enter करें (रुपये में):");
        $task_data = $state['task_data'];
        $task_data['link'] = $text;
        set_admin_state([
            'action' => 'task_add_reward',
            'task_data' => $task_data
        ], $admin_id);
    }

    elseif ($action === 'task_add_reward') {
        $telegram->deleteMessage($chat_id, $message['message_id']);
        $reward = (float)$text;
        $task_data = $state['task_data'];
        $task_data['reward'] = $reward;
        $telegram->sendMessage($admin_id, "📊 अब Task की Quantity enter करें (कितने users कर सकते हैं):");
        set_admin_state([
            'action' => 'task_add_qty',
            'task_data' => $task_data
        ], $admin_id);
    }

    elseif ($action === 'task_add_qty') {
        $telegram->deleteMessage($chat_id, $message['message_id']);
        $qty = (int)$text;
        $task_data = $state['task_data'];
        $task_data['quantity'] = $qty;

        $msg = "📂 **Select Task Category**\n\nAvailable categories:\n1️⃣ Download & Register\n2️⃣ Join Telegram Channel\n3️⃣ Follow Social Media\n4️⃣ Referral Tasks\n5️⃣ General\n\nया कोई अन्य category का नाम type करें:";
        $telegram->sendMessage($admin_id, $msg);
        set_admin_state([
            'action' => 'task_add_category',
            'task_data' => $task_data
        ], $admin_id);
    }

    elseif ($action === 'task_add_category') {
        $telegram->deleteMessage($chat_id, $message['message_id']);
        clear_admin_state($admin_id);
        
        $task_data = $state['task_data'];
        $task_data['category'] = $text;
        $task_id = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );

        $task_data['id'] = $task_id;
        $task_data['active'] = true;
        $task_data['completed_count'] = 0;
        $task_data['created_at'] = microtime(true);

        add_task($task_data);

        $telegram->sendMessage($admin_id, "✅ Task Category set!\n\n📝 Title: {$task_data['title']}\n📄 Description: {$task_data['description']}\n🔗 Link: {$task_data['link']}\n💰 Reward: ₹{$task_data['reward']}\n📊 Quantity: {$task_data['quantity']}\n📂 Category: {$task_data['category']}\n\n✅ Task successfully created!");

        $msg_text = "🔔 **New Task Available!**\n\n📋 {$task_data['title']}\n📂 Category: {$task_data['category']}\n💰 Reward: ₹{$task_data['reward']}\n\nGet task now: /newtask";
        list($success, $failed) = broadcast_notification($msg_text, $telegram);
        $telegram->sendMessage($admin_id, "📢 Notification sent to users!\n✅ Success: {$success}\n❌ Failed: {$failed}");

        log_activity($admin_id, 'admin_task_added', [
            'task_id' => $task_id,
            'title' => $task_data['title'],
            'category' => $task_data['category'],
            'reward' => $task_data['reward'],
            'notified' => $success
        ]);
    }

    // Task Editing Inputs
    elseif ($action === 'task_edit_title') {
        $task_id = $state['task_id'];
        clear_admin_state($admin_id);
        $bot_data = get_bot_data();
        foreach ($bot_data['tasks'] as &$task) {
            if ($task['id'] == $task_id) {
                $old = $task['title'];
                $task['title'] = $text;
                save_bot_data($bot_data);
                $telegram->sendMessage($admin_id, "✅ Task title updated!\n\nOld: {$old}\nNew: {$text}");
                log_activity($admin_id, 'admin_task_edited', ['task_id' => $task_id, 'field' => 'title', 'new_value' => $text]);
                break;
            }
        }
    }

    elseif ($action === 'task_edit_desc') {
        $task_id = $state['task_id'];
        clear_admin_state($admin_id);
        $bot_data = get_bot_data();
        foreach ($bot_data['tasks'] as &$task) {
            if ($task['id'] == $task_id) {
                $task['description'] = $text;
                save_bot_data($bot_data);
                $telegram->sendMessage($admin_id, "✅ Task description updated!\n\n{$text}");
                log_activity($admin_id, 'admin_task_edited', ['task_id' => $task_id, 'field' => 'description']);
                break;
            }
        }
    }

    elseif ($action === 'task_edit_link') {
        $task_id = $state['task_id'];
        clear_admin_state($admin_id);
        $bot_data = get_bot_data();
        foreach ($bot_data['tasks'] as &$task) {
            if ($task['id'] == $task_id) {
                $task['link'] = $text;
                save_bot_data($bot_data);
                $telegram->sendMessage($admin_id, "✅ Task link updated!\n\n{$text}");
                log_activity($admin_id, 'admin_task_edited', ['task_id' => $task_id, 'field' => 'link']);
                break;
            }
        }
    }

    elseif ($action === 'task_edit_reward') {
        $task_id = $state['task_id'];
        clear_admin_state($admin_id);
        $reward = (float)$text;
        $bot_data = get_bot_data();
        foreach ($bot_data['tasks'] as &$task) {
            if ($task['id'] == $task_id) {
                $old = $task['reward'];
                $task['reward'] = $reward;
                save_bot_data($bot_data);
                $telegram->sendMessage($admin_id, "✅ Task reward updated!\n\nOld: ₹{$old}\nNew: ₹{$reward}");
                log_activity($admin_id, 'admin_task_edited', ['task_id' => $task_id, 'field' => 'reward', 'new_value' => $reward]);
                break;
            }
        }
    }

    elseif ($action === 'task_edit_qty') {
        $task_id = $state['task_id'];
        clear_admin_state($admin_id);
        $qty = (int)$text;
        $bot_data = get_bot_data();
        foreach ($bot_data['tasks'] as &$task) {
            if ($task['id'] == $task_id) {
                $old = $task['quantity'] ?? 999999;
                $task['quantity'] = $qty;
                save_bot_data($bot_data);
                $telegram->sendMessage($admin_id, "✅ Task quantity updated!\n\nOld: {$old}\nNew: {$qty}");
                log_activity($admin_id, 'admin_task_edited', ['task_id' => $task_id, 'field' => 'quantity', 'new_value' => $qty]);
                break;
            }
        }
    }

    elseif ($action === 'task_edit_category') {
        $task_id = $state['task_id'];
        clear_admin_state($admin_id);
        $bot_data = get_bot_data();
        foreach ($bot_data['tasks'] as &$task) {
            if ($task['id'] == $task_id) {
                $old = $task['category'] ?? 'General';
                $task['category'] = $text;
                save_bot_data($bot_data);
                $telegram->sendMessage($admin_id, "✅ Task category updated!\n\n📂 Old: {$old}\n📂 New: {$text}");
                log_activity($admin_id, 'admin_task_edited', ['task_id' => $task_id, 'field' => 'category', 'new_value' => $text]);
                break;
            }
        }
    }

    elseif ($action === 'rename_category') {
        $old = $state['old_category'];
        clear_admin_state($admin_id);
        $telegram->deleteMessage($chat_id, $message['message_id']);
        
        if ($old === $text) {
            $telegram->sendMessage($admin_id, "❌ New name is same as old name!");
            return;
        }

        $bot_data = get_bot_data();
        $updated = 0;
        foreach ($bot_data['tasks'] as &$task) {
            if (($task['category'] ?? 'General') === $old) {
                $task['category'] = $text;
                $updated++;
            }
        }
        save_bot_data($bot_data);

        $telegram->sendMessage($admin_id, "✅ Category Renamed!\n\nOld name: {$old}\nNew name: {$text}\nTasks updated: {$updated}");
        log_activity($admin_id, 'admin_category_renamed', [
            'old_category' => $old,
            'new_category' => $text,
            'tasks_updated' => $updated
        ]);
    }

    elseif ($action === 'channel_add_details') {
        clear_admin_state($admin_id);
        $parts = explode('|', $text);
        if (count($parts) !== 2) {
            $telegram->sendMessage($admin_id, "❌ Invalid format!\n\nकृपया सही format में भेजें:\n`channel_username|channel_name`\n\nExample: myawesomechannel|My Awesome Channel");
            return;
        }
        $username = trim(str_replace('@', '', $parts[0]));
        $name = trim($parts[1]);

        list($success, $msg) = add_required_channel($username, $name);
        if ($success) {
            $telegram->sendMessage($admin_id, "✅ Channel Added!\n\n📢 {$name}\n@{$username}\n\n⚠️ Bot must be admin in channel!\n✅ Users need to join to use bot.");
            log_activity($admin_id, 'channel_added', ['channel_username' => $username, 'channel_name' => $name]);
        } else {
            $telegram->sendMessage($admin_id, "❌ {$msg}");
        }
    }
}

/**
 * Handle broadcast notification to all active users
 */
function broadcast_notification($text, Telegram $telegram, $exclude_id = null) {
    $users = get_all_users_data();
    $success = 0;
    $failed = 0;
    $blocked = 0;

    foreach ($users as $id_str => $user) {
        $id = (int)$id_str;
        if ($exclude_id && $id === (int)$exclude_id) continue;
        if (is_user_blocked($id)) {
            $blocked++;
            continue;
        }

        try {
            $res = $telegram->sendMessage($id, $text, ['parse_mode' => 'Markdown']);
            if ($res) {
                $success++;
            } else {
                $failed++;
            }
            usleep(50000); // 0.05s delay matching python's time.sleep(0.05)
        } catch (Exception $e) {
            $failed++;
        }
    }

    return [$success, $failed, $blocked];
}

/**
 * Paginated user list rendering
 */
function show_users_page($chat_id, $message_id, $page, $per_page, Telegram $telegram) {
    $users = get_all_users_data();
    $total = count($users);
    $total_pages = ceil($total / $per_page);
    
    $start = $page * $per_page;
    $users_slice = array_slice($users, $start, $per_page, true);

    $msg = "👥 **All Users** (Page " . ($page + 1) . "/{$total_pages})\n\n";
    $keyboard = ['inline_keyboard' => []];

    foreach ($users_slice as $uid => $udata) {
        $name = $udata['first_name'] ?? 'Unknown';
        $balance = $udata['balance'] ?? 0;
        $tcount = count($udata['completed_tasks'] ?? []);
        
        $btn_text = "{$name} (ID: {$uid}) - ₹{$balance} | {$tcount} tasks";
        $keyboard['inline_keyboard'][] = [
            ['text' => $btn_text, 'callback_data' => "admin_view_user_{$uid}"]
        ];
    }

    $nav = [];
    if ($page > 0) {
        $nav[] = ['text' => '◀️ Previous', 'callback_data' => 'admin_page_' . ($page - 1)];
    }
    if ($page < $total_pages - 1) {
        $nav[] = ['text' => 'Next ▶️', 'callback_data' => 'admin_page_' . ($page + 1)];
    }
    if (!empty($nav)) {
        $keyboard['inline_keyboard'][] = $nav;
    }

    $keyboard['inline_keyboard'][] = [
        ['text' => '🔙 Back to Menu', 'callback_data' => 'admin_back']
    ];

    $telegram->editMessageText($chat_id, $message_id, $msg, [
        'reply_markup' => json_encode($keyboard),
        'parse_mode' => 'Markdown'
    ]);
}

/**
 * Detailed user settings/stats rendering
 */
function show_user_details($chat_id, $message_id, $user_id, Telegram $telegram) {
    $user = get_user_data($user_id);
    if (empty($user)) {
        $telegram->editMessageText($chat_id, $message_id, "❌ User not found");
        return;
    }

    $bot_data = get_bot_data();
    $settings = $bot_data['settings'] ?? [];

    $custom_ref = get_user_custom_setting($user_id, 'referral_reward', null);
    $ref_disp = $custom_ref !== null ? "₹{$custom_ref} (Custom)" : "₹" . ($settings['referral_reward'] ?? REFERRAL_REWARD) . " (Default)";

    $custom_mile = get_user_custom_setting($user_id, 'milestone_count', null);
    $mile_disp = $custom_mile !== null ? "{$custom_mile} (Custom)" : ($settings['referral_milestone_count'] ?? REFERRAL_MILESTONE_COUNT) . " (Default)";

    $custom_mrew = get_user_custom_setting($user_id, 'milestone_reward', null);
    $mrew_disp = $custom_mrew !== null ? "₹{$custom_mrew} (Custom)" : "₹" . ($settings['referral_milestone_reward'] ?? REFERRAL_MILESTONE_REWARD) . " (Default)";

    $custom_wel = get_user_custom_setting($user_id, 'welcome_bonus', null);
    $wel_disp = $custom_wel !== null ? "₹{$custom_wel} (Custom)" : "₹" . ($settings['default_welcome_bonus'] ?? DEFAULT_WELCOME_BONUS) . " (Default)";

    $joined = date('Y-m-d H:i', $user['joined_at']);

    $msg = "👤 **User Details**\n\n" .
           "**Basic Info:**\n" .
           "• ID: `{$user_id}`\n" .
           "• Name: {$user['first_name']}\n" .
           "• Username: @" . ($user['username'] ?: 'N/A') . "\n" .
           "• Language: " . ($user['language'] ?? 'hindi') . "\n" .
           "• Joined: {$joined}\n\n" .
           "**Balance & Earnings:**\n" .
           "• Current Balance: ₹" . ($user['balance'] ?? 0) . "\n" .
           "• Total Earnings: ₹" . ($user['total_earnings'] ?? 0) . "\n\n" .
           "**Activity:**\n" .
           "• Completed Tasks: " . count($user['completed_tasks'] ?? []) . "\n" .
           "• Referrals: " . ($user['referrals'] ?? 0) . "\n" .
           "• Referred By: " . ($user['referred_by'] ?: 'None') . "\n\n" .
           "**Custom Settings:**\n" .
           "• Referral Reward: {$ref_disp}\n" .
           "• Milestone Count: {$mile_disp}\n" .
           "• Milestone Reward: {$mrew_disp}\n" .
           "• Welcome Bonus: {$wel_disp}";

    $keyboard = [
        'inline_keyboard' => [
            [['text' => '✏️ Edit Settings', 'callback_data' => "admin_edit_user_{$user_id}"]],
            [['text' => '🔙 Back', 'callback_data' => 'admin_users_list']]
        ]
    ];

    $telegram->editMessageText($chat_id, $message_id, $msg, [
        'reply_markup' => json_encode($keyboard),
        'parse_mode' => 'Markdown'
    ]);
}

/**
 * Edit settings inline keyboard for target user
 */
function show_user_edit_options($chat_id, $message_id, $user_id, Telegram $telegram) {
    $msg = "✏️ **Edit User Settings**\n\nUser ID: `{$user_id}`\n\nक्या edit करना चाहते हैं?";
    $keyboard = [
        'inline_keyboard' => [
            [['text' => '💰 Set Referral Reward', 'callback_data' => "admin_set_ref_reward_{$user_id}"]],
            [['text' => '🎯 Set Milestone Count', 'callback_data' => "admin_set_milestone_count_{$user_id}"]],
            [['text' => '🎁 Set Milestone Reward', 'callback_data' => "admin_set_milestone_reward_{$user_id}"]],
            [['text' => '🎉 Set Welcome Bonus', 'callback_data' => "admin_set_welcome_bonus_{$user_id}"]],
            [
                ['text' => '➕ Add Balance', 'callback_data' => "admin_add_balance_{$user_id}"],
                ['text' => '➖ Deduct Balance', 'callback_data' => "admin_deduct_balance_{$user_id}"]
            ],
            [['text' => '🔙 Back', 'callback_data' => "admin_view_user_{$user_id}"]]
        ]
    ];

    $telegram->editMessageText($chat_id, $message_id, $msg, [
        'reply_markup' => json_encode($keyboard),
        'parse_mode' => 'Markdown'
    ]);
}

/**
 * Callback routing logic
 */
function handle_callback_query($callback_query, Telegram $telegram) {
    $call_id = $callback_query['id'];
    $data = $callback_query['data'];
    $user_id = $callback_query['from']['id'];
    $chat_id = $callback_query['message']['chat']['id'] ?? $user_id;
    $message_id = $callback_query['message']['message_id'] ?? null;

    $lang = user_exists($user_id) ? get_user_language($user_id) : 'hindi';

    // Verification approve/reject/block queries
    if (strpos($data, 'approve_') === 0 || strpos($data, 'reject_') === 0 || strpos($data, 'block_') === 0) {
        if (is_admin($user_id)) {
            handle_verification_callbacks($callback_query, $telegram);
            return;
        }
    }

    // Admin Panel Callback Query Routing
    if (strpos($data, 'admin_') === 0) {
        if (!is_admin($user_id)) return;
        handle_admin_callbacks($callback_query, $telegram);
        return;
    }

    // Language selection callback
    if (strpos($data, 'lang_') === 0) {
        $selected_lang = explode('_', $data)[1];
        set_user_language($user_id, $selected_lang);
        $telegram->editMessageText($chat_id, $message_id, get_message($selected_lang, 'language_changed'));
        $telegram->sendMessage($user_id, get_message($selected_lang, 'menu_text'));
        log_activity($user_id, 'language_changed', ['language' => $selected_lang]);
        $telegram->answerCallbackQuery($call_id);
        return;
    }

    // Category select callback
    if (strpos($data, 'category_') === 0) {
        if (is_user_blocked($user_id)) {
            $telegram->answerCallbackQuery($call_id, get_message($lang, 'user_blocked'));
            return;
        }
        $category = substr($data, 9);
        $tasks = get_tasks_by_category($category, $user_id);
        if (empty($tasks)) {
            $telegram->answerCallbackQuery($call_id, "❌ No tasks available in this category");
            return;
        }

        $msg = get_message($lang, 'task_list_header');
        $keyboard = ['inline_keyboard' => []];
        foreach ($tasks as $t) {
            $keyboard['inline_keyboard'][] = [
                ['text' => "📝 {$t['title']} | 💰 ₹{$t['reward']}", 'callback_data' => "view_task_" . $t['id']]
            ];
        }
        $keyboard['inline_keyboard'][] = [
            ['text' => '🔙 Back to Categories', 'callback_data' => 'back_to_categories']
        ];

        $telegram->editMessageText($chat_id, $message_id, $msg, [
            'reply_markup' => json_encode($keyboard),
            'parse_mode' => 'Markdown'
        ]);
        log_activity($user_id, 'category_selected', ['category' => $category, 'tasks_count' => count($tasks)]);
        $telegram->answerCallbackQuery($call_id);
        return;
    }

    // Back to categories callback
    if ($data === 'back_to_categories') {
        $categories = get_task_categories();
        $msg = get_message($lang, 'select_category');
        $keyboard = create_category_keyboard($categories);
        $telegram->editMessageText($chat_id, $message_id, $msg, [
            'reply_markup' => json_encode($keyboard),
            'parse_mode' => 'Markdown'
        ]);
        $telegram->answerCallbackQuery($call_id);
        return;
    }

    // View task callback
    if (strpos($data, 'view_task_') === 0) {
        if (is_user_blocked($user_id)) {
            $telegram->answerCallbackQuery($call_id, get_message($lang, 'user_blocked'));
            return;
        }
        $task_id = substr($data, 10);
        $bot_data = get_bot_data();
        $tasks = $bot_data['tasks'] ?? [];
        
        $task = null;
        foreach ($tasks as $t) {
            if ($t['id'] === $task_id) {
                $task = $t;
                break;
            }
        }

        if (!$task) {
            $telegram->answerCallbackQuery($call_id, "❌ Task not found.");
            return;
        }

        $user_data = get_user_data($user_id);
        if (in_array($task_id, $user_data['completed_tasks'] ?? [])) {
            $telegram->answerCallbackQuery($call_id, "✅ You have already completed this task.");
            return;
        }

        set_user_current_task($user_id, $task_id);
        $task_msg = get_message($lang, 'task_assigned', [
            'title' => $task['title'],
            'description' => $task['description'],
            'link' => $task['link'],
            'reward' => $task['reward']
        ]);

        $telegram->editMessageText($chat_id, $message_id, $task_msg);
        log_activity($user_id, 'task_selected', ['task_id' => $task_id]);
        $telegram->answerCallbackQuery($call_id);
        return;
    }

    // Check membership callback
    if ($data === 'check_membership') {
        list($joined, $not_joined_channels, $all_channels) = check_user_joined_channels($user_id, $telegram);
        
        if ($joined) {
            // Process pending referral
            $pending = get_pending_referrals();
            if (!user_exists($user_id) && isset($pending[(string)$user_id])) {
                $referrer_id = $pending[(string)$user_id];
                $bot_data = get_bot_data();
                $settings = $bot_data['settings'] ?? [];

                $referral_reward = get_user_custom_setting($referrer_id, 'referral_reward', $settings['referral_reward'] ?? REFERRAL_REWARD);
                $milestone_count = get_user_custom_setting($referrer_id, 'milestone_count', $settings['referral_milestone_count'] ?? REFERRAL_MILESTONE_COUNT);
                $milestone_reward = get_user_custom_setting($referrer_id, 'milestone_reward', $settings['referral_milestone_reward'] ?? REFERRAL_MILESTONE_REWARD);

                create_user($user_id, $callback_query['from']['first_name'] ?? 'User', $callback_query['from']['username'] ?? '', $referrer_id);
                
                // Reward referrer
                add_user_balance($referrer_id, $referral_reward);
                increment_user_referrals($referrer_id);

                $updated_ref = get_user_data($referrer_id);
                $new_ref_count = $updated_ref['referrals'] ?? 0;

                // Milestone check
                if ($new_ref_count % $milestone_count === 0) {
                    add_user_balance($referrer_id, $milestone_reward);
                    $telegram->sendMessage($referrer_id, "🎉 Milestone Bonus!\n\nआपने {$milestone_count} referrals complete किए हैं!\nबोनस: ₹{$milestone_reward}");
                }

                $telegram->sendMessage($referrer_id, "🎉 New Referral!\n\nआपका एक friend बॉट में join कर गया!\nरिवॉर्ड: ₹{$referral_reward}\nTotal Referrals: {$new_ref_count}");

                // New User Welcome bonus
                $new_welcome = get_user_custom_setting($user_id, 'welcome_bonus', $settings['default_welcome_bonus'] ?? DEFAULT_WELCOME_BONUS);
                add_user_balance($user_id, $new_welcome);

                unset($pending[(string)$user_id]);
                save_pending_referrals($pending);

                log_activity($user_id, 'new_user_registered', [
                    'referred_by' => $referrer_id,
                    'welcome_bonus' => $new_welcome
                ]);
            } 
            
            elseif (!user_exists($user_id)) {
                $bot_data = get_bot_data();
                $settings = $bot_data['settings'] ?? [];
                $new_welcome = $settings['default_welcome_bonus'] ?? DEFAULT_WELCOME_BONUS;

                create_user($user_id, $callback_query['from']['first_name'] ?? 'User', $callback_query['from']['username'] ?? '', null);
                add_user_balance($user_id, $new_welcome);

                log_activity($user_id, 'new_user_registered', [
                    'referred_by' => null,
                    'welcome_bonus' => $new_welcome
                ]);
            }

            $success_msg = ($lang === 'hindi') ? 
                "✅ बधाई हो! आपने सभी चैनल्स join कर लिए हैं।\n\nअब आप बॉट का उपयोग कर सकते हैं। /start दबाएं" :
                "✅ Congratulations! You have joined all required channels.\n\nYou can now use the bot. Press /start";

            $telegram->answerCallbackQuery($call_id, "✅ Verification successful!");
            $telegram->editMessageText($chat_id, $message_id, $success_msg);
            log_activity($user_id, 'channel_membership_verified', ['channels' => count($all_channels)]);
        } else {
            $fail_msg = ($lang === 'hindi') ? 
                "❌ आपने अभी तक सभी चैनल्स join नहीं किए हैं।\n\nकृपया नीचे दिए गए चैनल्स को join करें:\n\n" :
                "❌ You haven't joined all channels yet.\n\nPlease join the following channels:\n\n";

            foreach ($not_joined_channels as $i => $ch) {
                $num = $i + 1;
                $fail_msg .= "{$num}. {$ch['name']} (@{$ch['username']})\n";
            }

            $fail_msg .= ($lang === 'hindi') ? 
                "\nजoin करने के बाद फिर से 'Check Membership' दबाएं" :
                "\nAfter joining, click 'Check Membership' again";

            $keyboard = create_join_channels_keyboard($not_joined_channels);
            $telegram->answerCallbackQuery($call_id, "❌ Please join all channels first");
            
            $telegram->editMessageText($chat_id, $message_id, $fail_msg, [
                'reply_markup' => json_encode($keyboard)
            ]);
        }
        return;
    }
}

/**
 * Handle Admin Actions Callbacks
 */
function handle_admin_callbacks($callback_query, Telegram $telegram) {
    $call_id = $callback_query['id'];
    $data = $callback_query['data'];
    $admin_id = $callback_query['from']['id'];
    $chat_id = $callback_query['message']['chat']['id'];
    $message_id = $callback_query['message']['message_id'];

    if ($data === 'admin_users_list' || $data === 'admin_stats') {
        $users = get_all_users_data();
        if (empty($users)) {
            $telegram->editMessageText($chat_id, $message_id, "❌ कोई user नहीं है");
            return;
        }
        show_users_page($chat_id, $message_id, 0, 10, $telegram);
    }
    
    elseif ($data === 'admin_referral_settings') {
        $telegram->editMessageText($chat_id, $message_id, "🔍 User ID enter करें जिसके referral settings change करने हैं:");
        set_admin_state([
            'action' => 'search_user_for_referral',
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif ($data === 'admin_adjust_balance') {
        $telegram->editMessageText($chat_id, $message_id, "🔍 User ID enter करें जिसका balance adjust करना है:");
        set_admin_state([
            'action' => 'search_user_for_balance',
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif ($data === 'admin_block_user') {
        $telegram->editMessageText($chat_id, $message_id, "🔍 User ID enter करें जिसे block/unblock करना है:");
        set_admin_state([
            'action' => 'search_user_for_block',
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif ($data === 'admin_withdrawals') {
        $bot_data = get_bot_data();
        $requests = $bot_data['withdrawal_requests'] ?? [];
        $pending = array_filter($requests, function($w) {
            return ($w['status'] ?? '') === 'pending';
        });

        if (empty($pending)) {
            $keyboard = [
                'inline_keyboard' => [[['text' => '🔙 Back', 'callback_data' => 'admin_refresh']]]
            ];
            $telegram->editMessageText($chat_id, $message_id, "✅ कोई pending withdrawal नहीं है", [
                'reply_markup' => json_encode($keyboard)
            ]);
            return;
        }

        $msg = "💸 **Pending Withdrawals** (" . count($pending) . ")\n\n";
        $counter = 0;
        foreach ($counter as $w) {
            $msg .= "User: {$w['user_id']}\nAmount: ₹{$w['amount']}\nUPI: {$w['upi_id']}\n\n";
            $counter++;
            if ($counter >= 5) break; // Max 5 items matching python logic
        }

        $keyboard = [
            'inline_keyboard' => [[['text' => '🔙 Back', 'callback_data' => 'admin_refresh']]]
        ];

        $telegram->editMessageText($chat_id, $message_id, $msg, [
            'reply_markup' => json_encode($keyboard),
            'parse_mode' => 'Markdown'
        ]);
    }

    elseif ($data === 'admin_tasks') {
        $bot_data = get_bot_data();
        $tasks = $bot_data['tasks'] ?? [];

        $msg = "🎯 **Task Management**\n\n📋 Total Tasks: " . count($tasks) . "\n\n";

        if (!empty($tasks)) {
            $active = array_filter($tasks, function($t) { return $t['active'] ?? true; });
            $inactive = array_filter($tasks, function($t) { return !($t['active'] ?? true); });
            $msg .= "✅ Active: " . count($active) . "\n❌ Inactive: " . count($inactive) . "\n\n";

            $counter = 0;
            foreach ($tasks as $i => $task) {
                $status = ($task['active'] ?? true) ? '✅' : '❌';
                $completed = $task['completed_count'] ?? 0;
                $qty = $task['quantity'] ?? 999999;
                $cat = $task['category'] ?? 'General';
                $num = $counter + 1;
                $msg .= "{$num}. {$status} {$task['title']}\n   Category: {$cat} | Reward: ₹{$task['reward']} | Done: {$completed}/{$qty}\n\n";
                $counter++;
                if ($counter >= 5) break;
            }
        } else {
            $msg .= "⚠️ No tasks available\n\n";
        }

        $keyboard = ['inline_keyboard' => [
            [
                ['text' => '➕ Add New Task', 'callback_data' => 'admin_task_add']
            ],
            [
                ['text' => '📂 Manage Categories', 'callback_data' => 'admin_manage_categories']
            ]
        ]];

        if (!empty($tasks)) {
            // Prepend view all button inside inline row 1
            array_unshift($keyboard['inline_keyboard'], [
                ['text' => '➕ Add New Task', 'callback_data' => 'admin_task_add'],
                ['text' => '📋 View All Tasks', 'callback_data' => 'admin_task_view_0']
            ]);
            // Remove the duplicate single Add button
            unset($keyboard['inline_keyboard'][1]);
            $keyboard['inline_keyboard'] = array_values($keyboard['inline_keyboard']);
        }

        $keyboard['inline_keyboard'][] = [['text' => '🔙 Back', 'callback_data' => 'admin_refresh']];

        $telegram->editMessageText($chat_id, $message_id, $msg, [
            'reply_markup' => json_encode($keyboard),
            'parse_mode' => 'Markdown'
        ]);
    }

    elseif ($data === 'admin_message_center') {
        $msg = "📨 **Message Center**\n\nChoose message type:\n\n👤 **Single User** - Send message to specific user\n📢 **Broadcast** - Send message to all users";
        $keyboard = [
            'inline_keyboard' => [
                [['text' => '👤 Send to Single User', 'callback_data' => 'admin_msg_single']],
                [['text' => '📢 Broadcast to All Users', 'callback_data' => 'admin_msg_broadcast']],
                [['text' => '🔙 Back', 'callback_data' => 'admin_refresh']]
            ]
        ];
        $telegram->editMessageText($chat_id, $message_id, $msg, [
            'reply_markup' => json_encode($keyboard),
            'parse_mode' => 'Markdown'
        ]);
    }

    elseif ($data === 'admin_msg_single') {
        $telegram->editMessageText($chat_id, $message_id, "👤 **Send Message to Single User**\n\nUser ID enter करें जिसे message भेजना है:", [
            'parse_mode' => 'Markdown'
        ]);
        set_admin_state([
            'action' => 'msg_single_get_user',
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif ($data === 'admin_msg_broadcast') {
        $telegram->editMessageText($chat_id, $message_id, "📢 **Broadcast Message to All Users**\n\nवह message type करें जो सभी users को भेजना है:", [
            'parse_mode' => 'Markdown'
        ]);
        set_admin_state([
            'action' => 'msg_broadcast_get_message',
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif ($data === 'admin_task_add') {
        $telegram->editMessageText($chat_id, $message_id, "➕ **Add New Task**\n\n📝 Task का Title enter करें:", [
            'parse_mode' => 'Markdown'
        ]);
        set_admin_state([
            'action' => 'task_add_title',
            'message_id' => $message_id,
            'task_data' => []
        ], $admin_id);
    }

    elseif (strpos($data, 'admin_task_view_') === 0) {
        $page = (int)substr($data, 16);
        $bot_data = get_bot_data();
        $tasks = $bot_data['tasks'] ?? [];

        $per_page = 5;
        $total_pages = ceil(count($tasks) / $per_page);
        $start = $page * $per_page;
        $slice = array_slice($tasks, $start, $per_page);

        $msg = "📋 **All Tasks** (Page " . ($page + 1) . "/{$total_pages})\n\n";

        foreach ($slice as $i => $task) {
            $num = $start + $i + 1;
            $status = ($task['active'] ?? true) ? '✅ Active' : '❌ Inactive';
            $completed = $task['completed_count'] ?? 0;
            $qty = $task['quantity'] ?? 999999;
            $msg .= "**{$num}. {$task['title']}**\n" .
                    "   Status: {$status}\n" .
                    "   Reward: ₹{$task['reward']}\n" .
                    "   Completed: {$completed}/{$qty}\n" .
                    "   Link: " . substr($task['link'], 0, 30) . "...\n\n";
        }

        $keyboard = ['inline_keyboard' => []];
        foreach ($slice as $task) {
            $keyboard['inline_keyboard'][] = [
                ['text' => '✏️ Edit', 'callback_data' => "admin_task_edit_" . $task['id']],
                ['text' => '🔄 Toggle', 'callback_data' => "admin_task_toggle_" . $task['id']],
                ['text' => '🗑 Delete', 'callback_data' => "admin_task_delete_" . $task['id']]
            ];
        }

        $nav = [];
        if ($page > 0) {
            $nav[] = ['text' => '⬅️ Previous', 'callback_data' => "admin_task_view_" . ($page - 1)];
        }
        if ($page < $total_pages - 1) {
            $nav[] = ['text' => '➡️ Next', 'callback_data' => "admin_task_view_" . ($page + 1)];
        }
        if (!empty($nav)) {
            $keyboard['inline_keyboard'][] = $nav;
        }

        $keyboard['inline_keyboard'][] = [
            ['text' => '🔙 Back to Tasks', 'callback_data' => 'admin_tasks']
        ];

        $telegram->editMessageText($chat_id, $message_id, $msg, [
            'reply_markup' => json_encode($keyboard),
            'parse_mode' => 'Markdown'
        ]);
    }

    elseif (strpos($data, 'admin_task_toggle_') === 0) {
        $task_id = substr($data, 18);
        $bot_data = get_bot_data();
        $status = 'Inactive';
        foreach ($bot_data['tasks'] as &$task) {
            if ($task['id'] == $task_id) {
                $task['active'] = !($task['active'] ?? true);
                $status = $task['active'] ? 'Active' : 'Inactive';
                save_bot_data($bot_data);
                $telegram->answerCallbackQuery($call_id, "✅ Task is now {$status}!");

                if ($task['active']) {
                    $msg_text = "🔔 **New Task Available!**\n\n📋 {$task['title']}\n💰 Reward: ₹{$task['reward']}\n\nGet task now: /newtask";
                    list($success, $failed) = broadcast_notification($msg_text, $telegram);
                    $telegram->sendMessage($admin_id, "📢 Task activated! Notification sent to {$success} users");
                }

                log_activity($admin_id, 'admin_task_toggled', ['task_id' => $task_id, 'active' => $task['active']]);
                break;
            }
        }
        // Refresh by simulating callback to admin_tasks
        $callback_query['data'] = 'admin_tasks';
        handle_admin_callbacks($callback_query, $telegram);
    }

    elseif (strpos($data, 'admin_task_delete_') === 0) {
        $task_id = substr($data, 18);
        $bot_data = get_bot_data();
        $tasks = $bot_data['tasks'] ?? [];
        $initial = count($tasks);
        
        $title = 'Task';
        foreach ($tasks as $t) {
            if ($t['id'] == $task_id) {
                $title = $t['title'];
                break;
            }
        }

        $tasks = array_values(array_filter($tasks, function($t) use ($task_id) {
            return $t['id'] != $task_id;
        }));

        if (count($tasks) < $initial) {
            $bot_data['tasks'] = $tasks;
            save_bot_data($bot_data);
            $telegram->answerCallbackQuery($call_id, "✅ Task '{$title}' deleted!");
            log_activity($admin_id, 'admin_task_deleted', ['task_id' => $task_id, 'title' => $title]);
        }
        
        $callback_query['data'] = 'admin_tasks';
        handle_admin_callbacks($callback_query, $telegram);
    }

    elseif (strpos($data, 'admin_task_edit_title_') === 0) {
        $task_id = substr($data, 22);
        $telegram->editMessageText($chat_id, $message_id, "📝 नया Task Title enter करें:");
        set_admin_state([
            'action' => 'task_edit_title',
            'task_id' => $task_id,
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif (strpos($data, 'admin_task_edit_desc_') === 0) {
        $task_id = substr($data, 21);
        $telegram->editMessageText($chat_id, $message_id, "📄 नया Task Description enter करें:");
        set_admin_state([
            'action' => 'task_edit_desc',
            'task_id' => $task_id,
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif (strpos($data, 'admin_task_edit_link_') === 0) {
        $task_id = substr($data, 21);
        $telegram->editMessageText($chat_id, $message_id, "🔗 नया Task Link enter करें:");
        set_admin_state([
            'action' => 'task_edit_link',
            'task_id' => $task_id,
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif (strpos($data, 'admin_task_edit_reward_') === 0) {
        $task_id = substr($data, 23);
        $telegram->editMessageText($chat_id, $message_id, "💰 नया Task Reward enter करें (रुपये में):");
        set_admin_state([
            'action' => 'task_edit_reward',
            'task_id' => $task_id,
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif (strpos($data, 'admin_task_edit_qty_') === 0) {
        $task_id = substr($data, 20);
        $telegram->editMessageText($chat_id, $message_id, "📊 नया Task Quantity enter करें (कितने users कर सकते हैं):");
        set_admin_state([
            'action' => 'task_edit_qty',
            'task_id' => $task_id,
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif (strpos($data, 'admin_task_edit_category_') === 0) {
        $task_id = substr($data, 25);
        $msg = "📂 **Edit Task Category**\n\nAvailable categories:\n1️⃣ Download & Register\n2️⃣ Join Telegram Channel\n3️⃣ Follow Social Media\n4️⃣ Referral Tasks\n5️⃣ General\n\nया कोई अन्य category का नाम type करें:";
        $telegram->editMessageText($chat_id, $message_id, $msg, ['parse_mode' => 'Markdown']);
        set_admin_state([
            'action' => 'task_edit_category',
            'task_id' => $task_id,
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif (strpos($data, 'admin_task_edit_') === 0) {
        $task_id = substr($data, 16);
        $bot_data = get_bot_data();
        $task = null;
        foreach ($bot_data['tasks'] as $t) {
            if ($t['id'] == $task_id) {
                $task = $t;
                break;
            }
        }

        if ($task) {
            $msg = "✏️ **Edit Task**\n\n" .
                   "📝 Title: {$task['title']}\n" .
                   "📄 Description: {$task['description']}\n" .
                   "🔗 Link: {$task['link']}\n" .
                   "💰 Reward: ₹{$task['reward']}\n" .
                   "📊 Quantity: " . ($task['quantity'] ?? 999999) . "\n" .
                   "📂 Category: " . ($task['category'] ?? 'General') . "\n" .
                   "✅ Status: " . (($task['active'] ?? true) ? 'Active' : 'Inactive') . "\n\n" .
                   "Select what to edit:";

            $keyboard = [
                'inline_keyboard' => [
                    [
                        ['text' => '📝 Title', 'callback_data' => "admin_task_edit_title_{$task_id}"],
                        ['text' => '📄 Description', 'callback_data' => "admin_task_edit_desc_{$task_id}"]
                    ],
                    [
                        ['text' => '🔗 Link', 'callback_data' => "admin_task_edit_link_{$task_id}"],
                        ['text' => '💰 Reward', 'callback_data' => "admin_task_edit_reward_{$task_id}"]
                    ],
                    [
                        ['text' => '📊 Quantity', 'callback_data' => "admin_task_edit_qty_{$task_id}"],
                        ['text' => '📂 Category', 'callback_data' => "admin_task_edit_category_{$task_id}"]
                    ],
                    [['text' => '🔙 Back', 'callback_data' => 'admin_task_view_0']]
                ]
            ];

            $telegram->editMessageText($chat_id, $message_id, $msg, [
                'reply_markup' => json_encode($keyboard),
                'parse_mode' => 'Markdown'
            ]);
        }
    }

    elseif ($data === 'admin_manage_categories') {
        $categories = get_task_categories();
        $msg = "📂 **Task Categories Management**\n\nAvailable Categories:\n\n";

        foreach ($categories as $i => $cat) {
            $num = $i + 1;
            $tasks = get_tasks_by_category($cat);
            $msg .= "{$num}. {$cat} (" . count($tasks) . " tasks)\n";
        }

        if (empty($categories)) {
            $msg .= "No categories found yet.\n";
        }

        $keyboard = ['inline_keyboard' => []];
        foreach ($categories as $cat) {
            $keyboard['inline_keyboard'][] = [
                ['text' => "📝 Edit: {$cat}", 'callback_data' => "admin_edit_category_{$cat}"]
            ];
        }
        $keyboard['inline_keyboard'][] = [['text' => '🔙 Back to Tasks', 'callback_data' => 'admin_tasks']];

        $telegram->editMessageText($chat_id, $message_id, $msg, [
            'reply_markup' => json_encode($keyboard),
            'parse_mode' => 'Markdown'
        ]);
    }

    elseif (strpos($data, 'admin_edit_category_') === 0) {
        $category = substr($data, 20);
        $tasks = get_tasks_by_category($category);

        $msg = "📝 **Edit Category: {$category}**\n\n📊 Tasks in this category: " . count($tasks) . "\n\n**Tasks:**\n";
        foreach ($tasks as $i => $t) {
            $num = $i + 1;
            $msg .= "{$num}. {$t['title']}\n   Reward: ₹{$t['reward']}\n";
        }

        $keyboard = [
            'inline_keyboard' => [
                [['text' => '✏️ Rename Category', 'callback_data' => "admin_rename_category_{$category}"]],
                [['text' => '🗑 Delete Category', 'callback_data' => "admin_delete_category_{$category}"]],
                [['text' => '🔙 Back to Categories', 'callback_data' => 'admin_manage_categories']]
            ]
        ];

        $telegram->editMessageText($chat_id, $message_id, $msg, [
            'reply_markup' => json_encode($keyboard),
            'parse_mode' => 'Markdown'
        ]);
    }

    elseif (strpos($data, 'admin_rename_category_') === 0) {
        $category = substr($data, 22);
        $telegram->editMessageText($chat_id, $message_id, "📝 **Rename Category**\n\nCurrent name: {$category}\n\nEnter new category name:", [
            'parse_mode' => 'Markdown'
        ]);
        set_admin_state([
            'action' => 'rename_category',
            'old_category' => $category,
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif (strpos($data, 'admin_delete_category_') === 0) {
        $category = substr($data, 22);
        $tasks = get_tasks_by_category($category);

        $msg = "🗑 **Delete Category: {$category}**\n\n⚠️ This will affect " . count($tasks) . " tasks!\n\nChoose action:\n" .
               "• **Move to General** - Move all tasks to General category\n" .
               "• **Delete All** - Delete all tasks in this category\n" .
               "• **Cancel** - Don't delete";

        $keyboard = [
            'inline_keyboard' => [
                [['text' => '📂 Move to General', 'callback_data' => "admin_move_category_{$category}"]],
                [['text' => '🗑 Delete All Tasks', 'callback_data' => "admin_delete_all_category_{$category}"]],
                [['text' => '❌ Cancel', 'callback_data' => "admin_edit_category_{$category}"]]
            ]
        ];

        $telegram->editMessageText($chat_id, $message_id, $msg, [
            'reply_markup' => json_encode($keyboard),
            'parse_mode' => 'Markdown'
        ]);
    }

    elseif (strpos($data, 'admin_move_category_') === 0) {
        $category = substr($data, 20);
        $bot_data = get_bot_data();
        $moved = 0;
        foreach ($bot_data['tasks'] as &$task) {
            if (($task['category'] ?? 'General') === $category) {
                $task['category'] = 'General';
                $moved++;
            }
        }
        save_bot_data($bot_data);
        $telegram->answerCallbackQuery($call_id, "✅ Moved {$moved} tasks to General");
        
        $callback_query['data'] = 'admin_manage_categories';
        handle_admin_callbacks($callback_query, $telegram);
    }

    elseif (strpos($data, 'admin_delete_all_category_') === 0) {
        $category = substr($data, 26);
        $bot_data = get_bot_data();
        $initial = count($bot_data['tasks'] ?? []);
        
        $bot_data['tasks'] = array_values(array_filter($bot_data['tasks'] ?? [], function($t) use ($category) {
            return ($t['category'] ?? 'General') !== $category;
        }));
        
        $deleted = $initial - count($bot_data['tasks']);
        save_bot_data($bot_data);
        $telegram->answerCallbackQuery($call_id, "✅ Deleted {$deleted} tasks");

        $callback_query['data'] = 'admin_manage_categories';
        handle_admin_callbacks($callback_query, $telegram);
    }

    elseif ($data === 'admin_channels') {
        $channels = get_required_channels();
        $msg = "📢 **Manage Required Channels**\n\n📋 Total Channels: " . count($channels) . "\n\n";

        foreach ($channels as $i => $ch) {
            $num = $i + 1;
            $msg .= "{$num}. **{$ch['name']}**\n   @{$ch['username']}\n\n";
        }
        if (empty($channels)) {
            $msg .= "⚠️ No required channels set\n\n";
        }

        $keyboard = ['inline_keyboard' => [
            [['text' => '➕ Add Channel', 'callback_data' => 'admin_channel_add']]
        ]];

        foreach ($channels as $ch) {
            $keyboard['inline_keyboard'][] = [
                ['text' => "🗑 Remove {$ch['name']}", 'callback_data' => "admin_channel_remove_" . $ch['username']]
            ];
        }

        $keyboard['inline_keyboard'][] = [['text' => '🔙 Back', 'callback_data' => 'admin_refresh']];

        $telegram->editMessageText($chat_id, $message_id, $msg, [
            'reply_markup' => json_encode($keyboard),
            'parse_mode' => 'Markdown'
        ]);
    }

    elseif ($data === 'admin_channel_add') {
        $msg = "➕ **Add Required Channel**\n\n" .
               "📝 Send channel details in this format:\n\n" .
               "`channel_username|channel_name`\n\n" .
               "**Example:**\n`myawesomechannel|My Awesome Channel`\n\nor\n`@myawesomechannel|My Awesome Channel`\n\n" .
               "⚠️ **Important:**\n" .
               "1. Channel must be PUBLIC (have a username)\n" .
               "2. Bot must be admin in the channel\n" .
               "3. Don't include @ in username (it will be added automatically)";
        $telegram->editMessageText($chat_id, $message_id, $msg, ['parse_mode' => 'Markdown']);
        set_admin_state([
            'action' => 'channel_add_details',
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif (strpos($data, 'admin_channel_remove_') === 0) {
        $username = substr($data, 21);
        list($success, $msg) = remove_required_channel($username);
        if ($success) {
            $telegram->answerCallbackQuery($call_id, "✅ Channel removed successfully!");
            log_activity($admin_id, 'channel_removed', ['channel_username' => $username]);
        } else {
            $telegram->answerCallbackQuery($call_id, "❌ {$msg}");
        }
        
        $callback_query['data'] = 'admin_channels';
        handle_admin_callbacks($callback_query, $telegram);
    }

    elseif ($data === 'admin_global_settings') {
        $bot_data = get_bot_data();
        $settings = $bot_data['settings'] ?? [];

        $msg = "⚙️ **Global Default Settings**\n\n" .
               "💸 Min Withdrawal: ₹" . ($settings['min_withdrawal'] ?? MINIMUM_WITHDRAWAL) . "\n" .
               "🔗 Referral Reward: ₹" . ($settings['referral_reward'] ?? REFERRAL_REWARD) . "\n" .
               "🎯 Milestone Count: " . ($settings['referral_milestone_count'] ?? REFERRAL_MILESTONE_COUNT) . "\n" .
               "🎁 Milestone Reward: ₹" . ($settings['referral_milestone_reward'] ?? REFERRAL_MILESTONE_REWARD) . "\n" .
               "🎉 Welcome Bonus: ₹" . ($settings['default_welcome_bonus'] ?? DEFAULT_WELCOME_BONUS) . "\n\n" .
               "ℹ️ These are default values for ALL users.";

        $keyboard = [
            'inline_keyboard' => [
                [['text' => '💸 Edit Min Withdrawal', 'callback_data' => 'admin_edit_global_min_withdrawal']],
                [['text' => '🔗 Edit Referral Reward', 'callback_data' => 'admin_edit_global_ref_reward']],
                [['text' => '🎯 Edit Milestone Count', 'callback_data' => 'admin_edit_global_milestone_count']],
                [['text' => '🎁 Edit Milestone Reward', 'callback_data' => 'admin_edit_global_milestone_reward']],
                [['text' => '🎉 Edit Welcome Bonus', 'callback_data' => 'admin_edit_global_welcome_bonus']],
                [['text' => '🔙 Back', 'callback_data' => 'admin_back']]
            ]
        ];

        $telegram->editMessageText($chat_id, $message_id, $msg, [
            'reply_markup' => json_encode($keyboard),
            'parse_mode' => 'Markdown'
        ]);
    }

    elseif ($data === 'admin_edit_global_min_withdrawal') {
        $telegram->editMessageText($chat_id, $message_id, "💸 सभी users के लिए Minimum Withdrawal amount enter करें (रुपये में):");
        set_admin_state([
            'action' => 'edit_global_min_withdrawal',
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif ($data === 'admin_edit_global_ref_reward') {
        $telegram->editMessageText($chat_id, $message_id, "🔗 सभी users के लिए Referral Reward enter करें (रुपये में):");
        set_admin_state([
            'action' => 'edit_global_ref_reward',
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif ($data === 'admin_edit_global_milestone_count') {
        $telegram->editMessageText($chat_id, $message_id, "🎯 सभी users के लिए Milestone Count enter करें (संख्या में):");
        set_admin_state([
            'action' => 'edit_global_milestone_count',
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif ($data === 'admin_edit_global_milestone_reward') {
        $telegram->editMessageText($chat_id, $message_id, "🎁 सभी users के लिए Milestone Reward enter करें (रुपये में):");
        set_admin_state([
            'action' => 'edit_global_milestone_reward',
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif ($data === 'admin_edit_global_welcome_bonus') {
        $telegram->editMessageText($chat_id, $message_id, "🎉 सभी users के लिए Welcome Bonus enter करें (रुपये में):");
        set_admin_state([
            'action' => 'edit_global_welcome_bonus',
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif ($data === 'admin_refresh' || $data === 'admin_back') {
        $admin_msg = get_admin_panel_text();
        $keyboard = get_admin_keyboard();
        $telegram->editMessageText($chat_id, $message_id, $admin_msg, [
            'reply_markup' => json_encode($keyboard),
            'parse_mode' => 'Markdown'
        ]);
    }

    elseif (strpos($data, 'admin_page_') === 0) {
        $page = (int)substr($data, 11);
        show_users_page($chat_id, $message_id, $page, 10, $telegram);
    }

    elseif (strpos($data, 'admin_view_user_') === 0) {
        $target_id = substr($data, 16);
        show_user_details($chat_id, $message_id, $target_id, $telegram);
    }

    elseif (strpos($data, 'admin_edit_user_') === 0) {
        $target_id = substr($data, 16);
        show_user_edit_options($chat_id, $message_id, $target_id, $telegram);
    }

    elseif (strpos($data, 'admin_set_ref_reward_') === 0) {
        $target_id = substr($data, 21);
        $telegram->editMessageText($chat_id, $message_id, "💰 User {$target_id} के लिए Referral Reward enter करें:\n\n(रुपये में, या 'default' type करें)");
        set_admin_state([
            'action' => 'set_ref_reward',
            'user_id' => $target_id,
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif (strpos($data, 'admin_set_milestone_count_') === 0) {
        $target_id = substr($data, 26);
        $telegram->editMessageText($chat_id, $message_id, "🎯 User {$target_id} के लिए Milestone Count enter करें:\n\n(number, या 'default' type करें)");
        set_admin_state([
            'action' => 'set_milestone_count',
            'user_id' => $target_id,
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif (strpos($data, 'admin_set_milestone_reward_') === 0) {
        $target_id = substr($data, 27);
        $telegram->editMessageText($chat_id, $message_id, "🎁 User {$target_id} के लिए Milestone Reward enter करें:\n\n(रुपये में, या 'default' type करें)");
        set_admin_state([
            'action' => 'set_milestone_reward',
            'user_id' => $target_id,
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif (strpos($data, 'admin_set_welcome_bonus_') === 0) {
        $target_id = substr($data, 24);
        $telegram->editMessageText($chat_id, $message_id, "🎉 User {$target_id} के लिए Welcome Bonus enter करें:\n\n(रुपये में, या 'default' type करें)");
        set_admin_state([
            'action' => 'set_welcome_bonus',
            'user_id' => $target_id,
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif (strpos($data, 'admin_add_balance_') === 0) {
        $target_id = substr($data, 18);
        $telegram->editMessageText($chat_id, $message_id, "💰 User {$target_id} के balance में add करने के लिए amount enter करें:");
        set_admin_state([
            'action' => 'add_balance',
            'user_id' => $target_id,
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif (strpos($data, 'admin_deduct_balance_') === 0) {
        $target_id = substr($data, 21);
        $telegram->editMessageText($chat_id, $message_id, "💸 User {$target_id} के balance से deduct करने के लिए amount enter करें:");
        set_admin_state([
            'action' => 'deduct_balance',
            'user_id' => $target_id,
            'message_id' => $message_id
        ], $admin_id);
    }

    elseif (strpos($data, 'admin_block_') === 0) {
        $target_id = substr($data, 12);
        block_user($target_id);
        $telegram->answerCallbackQuery($call_id, "✅ User {$target_id} blocked successfully!");
        $telegram->editMessageText($chat_id, $message_id, "🚫 User {$target_id} has been blocked");
        log_activity($admin_id, 'user_blocked_by_admin', ['user_id' => $target_id]);
        try {
            $telegram->sendMessage($target_id, "🚫 आपका account admin द्वारा block कर दिया गया है।");
        } catch (Exception $e) {}
    }

    elseif (strpos($data, 'admin_unblock_') === 0) {
        $target_id = substr($data, 14);
        unblock_user($target_id);
        $telegram->answerCallbackQuery($call_id, "✅ User {$target_id} unblocked successfully!");
        $telegram->editMessageText($chat_id, $message_id, "✅ User {$target_id} has been unblocked");
        log_activity($admin_id, 'user_unblocked_by_admin', ['user_id' => $target_id]);
        try {
            $telegram->sendMessage($target_id, "✅ आपका account unblock कर दिया गया है। अब आप bot use कर सकते हैं।");
        } catch (Exception $e) {}
    }
}

/**
 * Handle verification callback actions (approve task, reject task, approve withdrawal)
 */
function handle_verification_callbacks($callback_query, Telegram $telegram) {
    $call_id = $callback_query['id'];
    $data = $callback_query['data'];
    $admin_id = $callback_query['from']['id'];
    $chat_id = $callback_query['message']['chat']['id'];
    $message_id = $callback_query['message']['message_id'];

    if (strpos($data, 'approve_withdrawal_') === 0) {
        $request_id = substr($data, 19);
        $bot_data = get_bot_data();
        $requests = $bot_data['withdrawal_requests'] ?? [];
        
        $request = null;
        foreach ($requests as $req) {
            if ($req['id'] === $request_id) {
                $request = $req;
                break;
            }
        }

        if (!$request) {
            $telegram->editMessageText($chat_id, $message_id, "❌ Withdrawal request not found");
            return;
        }

        update_withdrawal_request_status($request_id, 'approved');
        $telegram->editMessageText($chat_id, $message_id, "✅ **Withdrawal Approved**\n\n👤 User: {$request['user_id']}\n💰 Amount: ₹{$request['amount']}\n💳 UPI ID: {$request['upi_id']}\n📅 Date: " . date('Y-m-d H:i', $request['timestamp']) . "\n✨ Payment approved", ['parse_mode' => 'Markdown']);
        
        try {
            $telegram->sendMessage($request['user_id'], "✅ **निकासी स्वीकृत**\n\n💰 राशि: ₹{$request['amount']}\n💳 UPI ID: {$request['upi_id']}\n✨ पेमेंट 24-48 घंटे में आपके खाते में आ जाएगी!");
        } catch (Exception $e) {}

        log_activity(ADMIN_ID, 'withdrawal_approved', [
            'request_id' => $request_id,
            'user_id' => $request['user_id'],
            'amount' => $request['amount']
        ]);
    }
    
    elseif (strpos($data, 'reject_withdrawal_') === 0) {
        $request_id = substr($data, 18);
        $bot_data = get_bot_data();
        $requests = $bot_data['withdrawal_requests'] ?? [];
        
        $request = null;
        foreach ($requests as $req) {
            if ($req['id'] === $request_id) {
                $request = $req;
                break;
            }
        }

        if (!$request) {
            $telegram->editMessageText($chat_id, $message_id, "❌ Withdrawal request not found");
            return;
        }

        add_user_balance($request['user_id'], $request['amount']);
        update_withdrawal_request_status($request_id, 'rejected');

        $telegram->editMessageText($chat_id, $message_id, "❌ **Withdrawal Rejected**\n\nUser: {$request['user_id']}\nAmount: ₹{$request['amount']}\nStatus: Rejected and refunded");
        
        try {
            $telegram->sendMessage($request['user_id'], "❌ **निकासी अस्वीकृत**\n\n💰 राशि: ₹{$request['amount']}\n💸 राशि वापस आपके बैलेंस में जोड़ दी गई है");
        } catch (Exception $e) {}

        log_activity(ADMIN_ID, 'withdrawal_rejected', [
            'request_id' => $request_id,
            'user_id' => $request['user_id'],
            'amount' => $request['amount']
        ]);
    }
    
    else {
        // Screenshot Verification Flow
        $parts = explode('_', $data);
        $action = $parts[0];
        $target_user_id = (int)$parts[1];

        if ($action === 'approve') {
            $task_id = $parts[2];
            $bot_data = get_bot_data();
            $task = null;
            foreach ($bot_data['tasks'] as &$t) {
                if ($t['id'] === $task_id) {
                    $task = $t;
                    $t['completed_count'] = ($t['completed_count'] ?? 0) + 1;
                    break;
                }
            }
            save_bot_data($bot_data);

            if (!$task) {
                $telegram->editMessageText($chat_id, $message_id, "❌ Task not found");
                return;
            }

            add_user_balance($target_user_id, $task['reward']);
            add_completed_task($target_user_id, $task_id);
            clear_user_current_task($target_user_id);

            $telegram->editMessageCaption($chat_id, $message_id, "✅ **Task Approved**\n\nUser: {$target_user_id}\nTask: {$task['title']}\nReward: ₹{$task['reward']}\nStatus: Approved", ['parse_mode' => 'Markdown']);
            
            try {
                $telegram->sendMessage($target_user_id, "✅ **कार्य स्वीकृत / Task Approved**\n\n🎯 कार्य: {$task['title']}\n💰 रिवॉर्ड: ₹{$task['reward']}\n✨ आपके खाते में राशि जोड़ दी गई है!", ['parse_mode' => 'Markdown']);
            } catch (Exception $e) {}

            log_activity($target_user_id, 'task_approved', [
                'task_id' => $task_id,
                'reward' => $task['reward'],
                'approved_by' => ADMIN_ID
            ]);
        }
        
        elseif ($action === 'reject') {
            $task_id = $parts[2];
            $bot_data = get_bot_data();
            $task = null;
            foreach ($bot_data['tasks'] as $t) {
                if ($t['id'] === $task_id) {
                    $task = $t;
                    break;
                }
            }

            if (!$task) {
                $telegram->editMessageText($chat_id, $message_id, "❌ Task not found");
                return;
            }

            clear_user_current_task($target_user_id);

            $telegram->editMessageCaption($chat_id, $message_id, "❌ **Task Rejected**\n\nUser: {$target_user_id}\nTask: {$task['title']}\nStatus: Rejected", ['parse_mode' => 'Markdown']);
            
            try {
                $telegram->sendMessage($target_user_id, "❌ **कार्य अस्वीकृत / Task Rejected**\n\n🎯 कार्य: {$task['title']}\n⚠️ कृपया सही स्क्रीनशॉट के साथ पुनः प्रयास करें", ['parse_mode' => 'Markdown']);
            } catch (Exception $e) {}

            log_activity($target_user_id, 'task_rejected', [
                'task_id' => $task_id,
                'rejected_by' => ADMIN_ID
            ]);
        }
        
        elseif ($action === 'block') {
            block_user($target_user_id);
            $telegram->editMessageCaption($chat_id, $message_id, "🚫 **User Blocked**\n\nUser ID: {$target_user_id}\nStatus: Blocked by admin", ['parse_mode' => 'Markdown']);
            
            try {
                $telegram->sendMessage($target_user_id, "🚫 **खाता बंद / Account Blocked**\n\nआपका खाता नकली स्क्रीनशॉट भेजने के कारण बंद कर दिया गया है।");
            } catch (Exception $e) {}

            log_activity($target_user_id, 'user_blocked', ['blocked_by' => ADMIN_ID]);
        }
    }
}