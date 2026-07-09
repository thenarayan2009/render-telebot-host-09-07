<?php
/**
 * Telegram Bot Configuration File
 */

// Bot credentials & Admins
define('BOT_TOKEN', '8213433040:AAFk1rWMQw0eAOeIGrGO7BaHYiP7VfL_tQs');
define('ADMIN_ID', 5367009004); // Primary admin ID
const ADMIN_IDS = [5367009004, 6580698563]; // Admin user IDs

// Global defaults
define('BOT_USERNAME', 'Tasktoearnmoneybot');
define('MINIMUM_WITHDRAWAL', 10);
define('REFERRAL_REWARD', 2);
define('REFERRAL_MILESTONE_COUNT', 5);
define('REFERRAL_MILESTONE_REWARD', 10);
define('DEFAULT_WELCOME_BONUS', 5);

// File locations
define('DATA_DIR', __DIR__ . '/data');
define('USERS_DATA_FILE', DATA_DIR . '/users_data.json');
define('BOT_DATA_FILE', DATA_DIR . '/bot_data.json');
define('BLOCKED_USERS_FILE', DATA_DIR . '/blocked_users.json');
define('ACTIVITY_LOG_FILE', DATA_DIR . '/activity_log.json');
define('TASK_SUBMISSIONS_FILE', DATA_DIR . '/task_submissions.json');
define('BACKUP_DIR', DATA_DIR . '/backups');
define('MAX_BACKUPS', 50);

// Persistence files for stateless webhook operation
define('ADMIN_STATE_FILE', DATA_DIR . '/admin_state.json');
define('PENDING_REFERRALS_FILE', DATA_DIR . '/pending_referrals.json');
define('USER_STATE_FILE', DATA_DIR . '/user_state.json');

// Multilingual Messages dictionary
const MESSAGES = [
    'hindi' => [
        'welcome' => "🎉 स्वागत है! Task Reward Bot में आपका स्वागत है!\n\n💰 कार्य पूरे करें और पैसे कमाएं\n📸 स्क्रीनशॉट भेजकर कार्य सत्यापित करें\n💵 न्यूनतम निकासी: ₹{min_withdrawal}\n🔗 रेफर करें और ₹{referral_reward} प्रति रेफरल पाएं\n🎁 वेलकम बोनस: ₹{welcome_bonus}\n\nनीचे दिए गए बटन का उपयोग करें:",
        'help' => "📚 सहायता\n\n🎯 सभी कार्य: सभी कार्य देखें\n💰 बैलेंस: अपना बैलेंस चेक करें\n💸 निकासी: पैसे निकालें (न्यूनतम ₹{min_withdrawal})\n🔗 रेफर: दोस्तों को रेफर करें\n❓ सहायता: यह मेसेज\n\n⚠️ महत्वपूर्ण नियम:\n• वास्तविक स्क्रीनशॉट भेजें\n• नकली स्क्रीनशॉट से बैन हो सकते हैं\n• एक कार्य केवल एक बार कर सकते हैं\n\n📞 सहायता के लिए एडमिन से संपर्क करें",
        'btn_new_task' => "🎯 सभी कार्य",
        'btn_balance' => "💰 बैलेंस",
        'btn_withdrawal' => "💸 निकासी",
        'btn_refer' => "🔗 रेफर",
        'btn_help' => "❓ सहायता",
        'btn_language' => "🌐 भाषा",
        'no_tasks' => "❌ कोई कार्य उपलब्ध नहीं\n⏳ नए कार्य के लिए बाद में आएं",
        'task_already_active' => "⚠️ आपका कार्य पहले से चालू है\n📸 स्क्रीनशॉट भेजें या /newtask दबाएं",
        'task_assigned' => "✅ कार्य सौंपा गया!\n\n📋 कार्य: {title}\n📝 विवरण: {description}\n🌐 लिंक: {link}\n💰 रिवार्ड: ₹{reward}\n\n📸 कार्य पूरा करने के बाद स्क्रीनशॉट भेजें",
        'balance_info' => "💰 आपका बैलेंस\n\n💵 उपलब्ध बैलेंस: ₹{balance}\n📊 कुल कमाई: ₹{total_earnings}\n🎯 पूर्ण कार्य: {completed_tasks}\n🔗 रेफरल्स: {referrals}",
        'insufficient_balance' => "❌ अपर्याप्त बैलेंस\n💰 आपका बैलेंस: ₹{balance}\n💸 न्यूनतम निकासी: ₹{min_withdrawal}",
        'enter_upi' => "💳 कृपया अपना UPI ID भेजें\nउदाहरण: 9876543210@paytm",
        'withdrawal_submitted' => "✅ निकासी अनुरोध भेजा गया\n⏳ एडमिन द्वारा सत्यापन की प्रतीक्षा करें\n💰 राशि: ₹{amount}\n🏦 UPI: {upi_id}",
        'referral_info' => "🔗 आपका रेफरल लिंक\n\n{referral_link}\n\n📊 आंकड़े:\n🔗 कुल रेफरल्स: {referrals_count}\n💰 रेफरल कमाई: ₹{referral_earnings}\n\n🎁 रेफरल रिवार्ड:\n• प्रत्येक रेफरल: ₹{referral_reward}\n• {milestone_count} रेफरल पर बोनस: ₹{milestone_reward}\n\n💡 अपने दोस्तों के साथ लिंक शेयर करें!",
        'no_active_task' => "❌ कोई सक्रिय कार्य नहीं\n🎯 पहले /newtask दबाएं",
        'screenshot_submitted' => "✅ स्क्रीनशॉट भेजा गया\n⏳ सत्यापन के लिए प्रतीक्षा करें\n📝 एडमिन जल्द ही आपके कार्य की जांच करेंगे",
        'user_blocked' => "🚫 आप इस बॉट का उपयोग नहीं कर सकते",
        'start_first' => "❌ कृपया पहले /start दबाएं",
        'invalid_format' => "❌ गलत फॉर्मेट। सही फॉर्मेट का उपयोग करें।",
        'select_language' => "🌐 भाषा चुनें\nSelect Language:",
        'language_changed' => "✅ भाषा बदली गई!",
        'menu_text' => "📋 मेनू के लिए /start दबाएं या नीचे दिए गए बटन का उपयोग करें",
        'welcome_bonus_received' => "🎁 वेलकम बोनस!\n\n💰 आपको ₹{amount} का वेलकम बोनस मिला है!",
        'task_approved' => "✅ कार्य स्वीकृत!\n\n📋 कार्य: {title}\n💰 रिवार्ड: ₹{reward}\n💵 नया बैलेंस: ₹{balance}",
        'task_rejected' => "❌ कार्य अस्वीकृत\n\n📋 कार्य: {title}\n📝 कारण: {reason}\n\n🔄 कृपया पुनः प्रयास करें",
        'task_limit_reached' => "⚠️ यह कार्य पूरा हो गया है\n📊 कार्य पूर्ण: {assigned}/{quantity}\n\n🎯 अन्य कार्य देखें: /newtask",
        'select_category' => "🎯 **कार्य श्रेणी चुनें**\n\nकृपया एक श्रेणी चुनें:",
        'task_list_header' => "📋 **उपलब्ध कार्य**\n\nकार्य चुनें:",
    ],
    'english' => [
        'welcome' => "🎉 Welcome to Task Reward Bot!\n\n💰 Complete tasks and earn money\n📸 Submit screenshots to verify tasks\n💵 Minimum withdrawal: ₹{min_withdrawal}\n🔗 Refer friends and earn ₹{referral_reward} per referral\n🎁 Welcome Bonus: ₹{welcome_bonus}\n\nUse the buttons below:",
        'help' => "📚 Help\n\n🎯 All Tasks: View available tasks\n💰 Balance: Check your balance\n💸 Withdrawal: Withdraw money (minimum ₹{min_withdrawal})\n🔗 Refer: Refer friends\n❓ Help: This message\n\n⚠️ Important Rules:\n• Submit real screenshots\n• Fake screenshots will result in ban\n• Each task can only be completed once\n\n📞 Contact admin for support",
        'btn_new_task' => "🎯 All Tasks",
        'btn_balance' => "💰 Balance",
        'btn_withdrawal' => "💸 Withdrawal",
        'btn_refer' => "🔗 Refer",
        'btn_help' => "❓ Help",
        'btn_language' => "🌐 Language",
        'no_tasks' => "❌ No tasks available\n⏳ Check back later for new tasks",
        'task_already_active' => "⚠️ You already have an active task\n📸 Submit screenshot or press /newtask",
        'task_assigned' => "✅ Task assigned!\n\n📋 Task: {title}\n📝 Description: {description}\n🌐 Link: {link}\n💰 Reward: ₹{reward}\n\n📸 Submit screenshot after completing the task",
        'balance_info' => "💰 Your Balance\n\n💵 Available Balance: ₹{balance}\n📊 Total Earnings: ₹{total_earnings}\n🎯 Completed Tasks: {completed_tasks}\n🔗 Referrals: {referrals}",
        'insufficient_balance' => "❌ Insufficient balance\n💰 Your balance: ₹{balance}\n💸 Minimum withdrawal: ₹{min_withdrawal}",
        'enter_upi' => "💳 Please send your UPI ID\nExample: 9876543210@paytm",
        'withdrawal_submitted' => "✅ Withdrawal request submitted\n⏳ Wait for admin verification\n💰 Amount: ₹{amount}\n🏦 UPI: {upi_id}",
        'referral_info' => "🔗 Your Referral Link\n\n{referral_link}\n\n📊 Statistics:\n🔗 Total Referrals: {referrals_count}\n💰 Referral Earnings: ₹{referral_earnings}\n\n🎁 Referral Rewards:\n• Each referral: ₹{referral_reward}\n• Bonus at {milestone_count} referrals: ₹{milestone_reward}\n\n💡 Share the link with your friends!",
        'no_active_task' => "❌ No active task\n🎯 Press /newtask first",
        'screenshot_submitted' => "✅ Screenshot submitted\n⏳ Waiting for verification\n📝 Admin will verify your task soon",
        'user_blocked' => "🚫 You are blocked from using this bot",
        'start_first' => "❌ Please press /start first",
        'invalid_format' => "❌ Invalid format. Please use correct format.",
        'select_language' => "🌐 Select Language\nभाषा चुनें:",
        'language_changed' => "✅ Language changed!",
        'menu_text' => "📋 Press /start for menu or use the buttons below",
        'welcome_bonus_received' => "🎁 Welcome Bonus!\n\n💰 You received ₹{amount} as welcome bonus!",
        'task_approved' => "✅ Task Approved!\n\n📋 Task: {title}\n💰 Reward: ₹{reward}\n💵 New Balance: ₹{balance}",
        'task_rejected' => "❌ Task Rejected\n\n📋 Task: {title}\n📝 Reason: {reason}\n\n🔄 Please try again",
        'task_limit_reached' => "⚠️ This task is full\n📊 Task Completed: {assigned}/{quantity}\n\n🎯 Try other tasks: /newtask",
        'select_category' => "🎯 **Select Task Category**\n\nPlease choose a category:",
        'task_list_header' => "📋 **Available Tasks**\n\nSelect a task:",
    ]
];

/**
 * Format message strings with arguments
 */
function get_message($lang, $key, $args = []) {
    if (!isset(MESSAGES[$lang])) {
        $lang = 'hindi';
    }
    $message = MESSAGES[$lang][$key] ?? MESSAGES['hindi'][$key] ?? 'Message not found';
    if (!empty($args)) {
        foreach ($args as $k => $v) {
            $message = str_replace('{' . $k . '}', $v, $message);
        }
    }
    return $message;
}