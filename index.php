<?php
// Bot configuration
define('BOT_TOKEN', getenv('BOT_TOKEN') ?: 'Place_Your_Token_Here');
define('API_URL', 'https://api.telegram.org/bot' . BOT_TOKEN . '/');
define('USERS_FILE', __DIR__ . '/data/users.json');
define('ERROR_LOG', __DIR__ . '/error.log');

// Ensure data directory exists
if (!file_exists(dirname(USERS_FILE))) {
    mkdir(dirname(USERS_FILE), 0755, true);
}

// Initialize data files if they don't exist
if (!file_exists(USERS_FILE)) {
    file_put_contents(USERS_FILE, json_encode([]));
    chmod(USERS_FILE, 0664);
}

if (!file_exists(ERROR_LOG)) {
    file_put_contents(ERROR_LOG, '');
    chmod(ERROR_LOG, 0664);
}

/**
 * Error logging function
 * 
 * @param string $message The error message to log
 * @return void
 */
function logError($message) {
    $timestamp = date('Y-m-d H:i:s');
    $log_message = "[$timestamp] $message\n";
    
    // Try to write to error log file
    $written = @file_put_contents(ERROR_LOG, $log_message, FILE_APPEND);
    
    // If file write fails, log to PHP error log as fallback
    if ($written === false) {
        error_log("Telegram Bot Error: $message");
    }
}

/**
 * Load users from JSON file
 * 
 * @return array Array of users
 */
function loadUsers() {
    try {
        if (!file_exists(USERS_FILE)) {
            return [];
        }
        
        $content = file_get_contents(USERS_FILE);
        if ($content === false) {
            logError("Failed to read users file");
            return [];
        }
        
        $users = json_decode($content, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            logError("JSON decode error: " . json_last_error_msg());
            return [];
        }
        
        return $users ?: [];
    } catch (Exception $e) {
        logError("Load users failed: " . $e->getMessage());
        return [];
    }
}

/**
 * Save users to JSON file
 * 
 * @param array $users Array of users to save
 * @return bool Success status
 */
function saveUsers($users) {
    try {
        // Create a backup before saving
        if (file_exists(USERS_FILE)) {
            $backup_file = USERS_FILE . '.backup';
            @copy(USERS_FILE, $backup_file);
        }
        
        $json = json_encode($users, JSON_PRETTY_PRINT);
        if ($json === false) {
            logError("JSON encode error: " . json_last_error_msg());
            return false;
        }
        
        $written = file_put_contents(USERS_FILE, $json, LOCK_EX);
        if ($written === false) {
            logError("Failed to write users file");
            return false;
        }
        
        // Set proper permissions
        chmod(USERS_FILE, 0664);
        
        return true;
    } catch (Exception $e) {
        logError("Save users failed: " . $e->getMessage());
        
        // Try to restore from backup
        $backup_file = USERS_FILE . '.backup';
        if (file_exists($backup_file)) {
            @copy($backup_file, USERS_FILE);
        }
        
        return false;
    }
}

/**
 * Send message to Telegram user
 * 
 * @param int $chat_id Chat ID
 * @param string $text Message text
 * @param array|null $keyboard Inline keyboard markup
 * @return bool Success status
 */
function sendMessage($chat_id, $text, $keyboard = null) {
    try {
        $params = [
            'chat_id' => $chat_id,
            'text' => $text,
            'parse_mode' => 'HTML'
        ];
        
        if ($keyboard !== null && is_array($keyboard)) {
            $params['reply_markup'] = json_encode([
                'inline_keyboard' => $keyboard
            ]);
        }
        
        $url = API_URL . 'sendMessage?' . http_build_query($params);
        
        // Use stream context for better error handling
        $context = stream_context_create([
            'http' => [
                'timeout' => 10,
                'ignore_errors' => true
            ]
        ]);
        
        $response = @file_get_contents($url, false, $context);
        
        if ($response === false) {
            logError("Failed to send message to chat $chat_id");
            return false;
        }
        
        $response_data = json_decode($response, true);
        if (!isset($response_data['ok']) || $response_data['ok'] !== true) {
            logError("Telegram API error: " . ($response_data['description'] ?? 'Unknown error'));
            return false;
        }
        
        return true;
    } catch (Exception $e) {
        logError("Send message failed: " . $e->getMessage());
        return false;
    }
}

/**
 * Answer callback query
 * 
 * @param string $callback_query_id Callback query ID
 * @param string $text Optional notification text
 * @return bool Success status
 */
function answerCallbackQuery($callback_query_id, $text = '') {
    try {
        $params = [
            'callback_query_id' => $callback_query_id
        ];
        
        if (!empty($text)) {
            $params['text'] = $text;
            $params['show_alert'] = false;
        }
        
        $url = API_URL . 'answerCallbackQuery?' . http_build_query($params);
        
        $context = stream_context_create([
            'http' => ['timeout' => 5]
        ]);
        
        $response = @file_get_contents($url, false, $context);
        
        return $response !== false;
    } catch (Exception $e) {
        logError("Answer callback query failed: " . $e->getMessage());
        return false;
    }
}

/**
 * Get main keyboard layout
 * 
 * @return array Keyboard layout
 */
function getMainKeyboard() {
    return [
        [['text' => '💰 Earn', 'callback_data' => 'earn'], ['text' => '💳 Balance', 'callback_data' => 'balance']],
        [['text' => '🏆 Leaderboard', 'callback_data' => 'leaderboard'], ['text' => '👥 Referrals', 'callback_data' => 'referrals']],
        [['text' => '🏧 Withdraw', 'callback_data' => 'withdraw'], ['text' => '❓ Help', 'callback_data' => 'help']]
    ];
}

/**
 * Generate unique referral code
 * 
 * @param int $chat_id Chat ID
 * @return string Referral code
 */
function generateReferralCode($chat_id) {
    return substr(md5($chat_id . time() . uniqid()), 0, 8);
}

/**
 * Get bot username from token
 * 
 * @return string Bot username
 */
function getBotUsername() {
    try {
        $url = API_URL . 'getMe';
        $context = stream_context_create([
            'http' => ['timeout' => 5]
        ]);
        
        $response = @file_get_contents($url, false, $context);
        if ($response !== false) {
            $data = json_decode($response, true);
            if (isset($data['ok']) && $data['ok'] && isset($data['result']['username'])) {
                return $data['result']['username'];
            }
        }
    } catch (Exception $e) {
        logError("Failed to get bot username: " . $e->getMessage());
    }
    
    // Fallback: extract from token
    return 'bot' . explode(':', BOT_TOKEN)[0];
}

/**
 * Process incoming update from Telegram
 * 
 * @param array $update Update data
 * @return void
 */
function processUpdate($update) {
    $users = loadUsers();
    
    // Handle message
    if (isset($update['message'])) {
        $message = $update['message'];
        $chat_id = $message['chat']['id'];
        $text = trim($message['text'] ?? '');
        $message_id = $message['message_id'];
        
        logError("Processing message from chat $chat_id: $text");
        
        // Create new user if doesn't exist
        if (!isset($users[$chat_id])) {
            $users[$chat_id] = [
                'balance' => 0,
                'last_earn' => 0,
                'referrals' => 0,
                'ref_code' => generateReferralCode($chat_id),
                'referred_by' => null,
                'joined_date' => date('Y-m-d H:i:s'),
                'username' => $message['chat']['username'] ?? '',
                'first_name' => $message['chat']['first_name'] ?? ''
            ];
            logError("New user created: $chat_id");
        }
        
        // Handle /start command
        if (strpos($text, '/start') === 0) {
            $ref = explode(' ', $text)[1] ?? null;
            
            // Process referral
            if ($ref && !$users[$chat_id]['referred_by']) {
                foreach ($users as $id => $user) {
                    if (isset($user['ref_code']) && $user['ref_code'] === $ref && $id != $chat_id) {
                        $users[$chat_id]['referred_by'] = $id;
                        $users[$id]['referrals'] = ($users[$id]['referrals'] ?? 0) + 1;
                        $users[$id]['balance'] = ($users[$id]['balance'] ?? 0) + 50; // Referral bonus
                        
                        // Notify referrer
                        sendMessage($id, 
                            "🎉 <b>New Referral!</b>\n\n" .
                            "Someone joined using your referral code!\n" .
                            "✨ You earned 50 points bonus!\n" .
                            "📊 Total referrals: {$users[$id]['referrals']}",
                            getMainKeyboard()
                        );
                        
                        logError("Referral processed: $chat_id referred by $id");
                        break;
                    }
                }
            }
            
            // Welcome message
            $bot_username = getBotUsername();
            $msg = "🎉 <b>Welcome to Earning Bot!</b>\n\n" .
                   "💰 Earn points by clicking the Earn button every minute\n" .
                   "👥 Invite friends and earn 50 points per referral\n" .
                   "🏧 Withdraw your earnings when you reach 100 points\n\n" .
                   "🔑 <b>Your Referral Code:</b> <code>{$users[$chat_id]['ref_code']}</code>\n" .
                   "📎 <b>Invite Link:</b>\nhttps://t.me/{$bot_username}?start={$users[$chat_id]['ref_code']}\n\n" .
                   "Use the buttons below to get started!";
            
            sendMessage($chat_id, $msg, getMainKeyboard());
        }
        
    } 
    // Handle callback query (button clicks)
    elseif (isset($update['callback_query'])) {
        $callback = $update['callback_query'];
        $chat_id = $callback['message']['chat']['id'];
        $message_id = $callback['message']['message_id'];
        $data = $callback['data'];
        $callback_id = $callback['id'];
        
        logError("Processing callback from chat $chat_id: $data");
        
        // Create new user if doesn't exist (shouldn't happen, but just in case)
        if (!isset($users[$chat_id])) {
            $users[$chat_id] = [
                'balance' => 0,
                'last_earn' => 0,
                'referrals' => 0,
                'ref_code' => generateReferralCode($chat_id),
                'referred_by' => null,
                'joined_date' => date('Y-m-d H:i:s')
            ];
        }
        
        $msg = '';
        $answer_text = '';
        
        switch ($data) {
            case 'earn':
                $time_diff = time() - ($users[$chat_id]['last_earn'] ?? 0);
                if ($time_diff < 60) {
                    $remaining = 60 - $time_diff;
                    $msg = "⏳ <b>Please Wait</b>\n\n" .
                           "You can earn again in <b>$remaining seconds</b>.\n" .
                           "Current balance: <b>{$users[$chat_id]['balance']}</b> points";
                    $answer_text = "Please wait $remaining seconds";
                } else {
                    $earn = 10;
                    $users[$chat_id]['balance'] = ($users[$chat_id]['balance'] ?? 0) + $earn;
                    $users[$chat_id]['last_earn'] = time();
                    
                    $msg = "✅ <b>Earning Successful!</b>\n\n" .
                           "✨ You earned <b>$earn points</b>!\n" .
                           "💰 New balance: <b>{$users[$chat_id]['balance']}</b> points\n\n" .
                           "⏱️ Come back in 60 seconds to earn again!";
                    $answer_text = "+$earn points earned!";
                }
                break;
                
            case 'balance':
                $msg = "💳 <b>Your Balance</b>\n\n" .
                       "💰 Points: <b>{$users[$chat_id]['balance']}</b>\n" .
                       "👥 Referrals: <b>{$users[$chat_id]['referrals']}</b>\n\n" .
                       "🏆 Keep earning to climb the leaderboard!";
                $answer_text = "Balance: {$users[$chat_id]['balance']} points";
                break;
                
            case 'leaderboard':
                // Calculate top users
                $leaderboard = [];
                foreach ($users as $id => $user) {
                    if (isset($user['balance']) && $user['balance'] > 0) {
                        $name = $user['first_name'] ?? "User " . substr($id, -4);
                        $leaderboard[$id] = [
                            'balance' => $user['balance'],
                            'name' => $name
                        ];
                    }
                }
                
                // Sort by balance descending
                uasort($leaderboard, function($a, $b) {
                    return $b['balance'] <=> $a['balance'];
                });
                
                $top_users = array_slice($leaderboard, 0, 10, true);
                
                $msg = "🏆 <b>Top Earners Leaderboard</b>\n\n";
                if (empty($top_users)) {
                    $msg .= "No earners yet. Be the first!";
                } else {
                    $position = 1;
                    foreach ($top_users as $id => $user) {
                        $medal = $position == 1 ? "🥇" : ($position == 2 ? "🥈" : ($position == 3 ? "🥉" : "📌"));
                        $msg .= "$medal <b>{$position}.</b> {$user['name']} — <b>{$user['balance']}</b> points\n";
                        $position++;
                    }
                }
                
                // Add user's position
                if (isset($users[$chat_id]['balance']) && $users[$chat_id]['balance'] > 0) {
                    $user_balance = $users[$chat_id]['balance'];
                    $position = 1;
                    foreach ($leaderboard as $id => $user) {
                        if ($id == $chat_id) {
                            $msg .= "\n📊 Your position: <b>#$position</b> with <b>$user_balance</b> points";
                            break;
                        }
                        $position++;
                    }
                }
                $answer_text = "Leaderboard updated";
                break;
                
            case 'referrals':
                $bot_username = getBotUsername();
                $ref_code = $users[$chat_id]['ref_code'] ?? generateReferralCode($chat_id);
                $users[$chat_id]['ref_code'] = $ref_code;
                
                $msg = "👥 <b>Referral System</b>\n\n" .
                       "🔑 <b>Your Referral Code:</b>\n<code>{$ref_code}</code>\n\n" .
                       "📎 <b>Your Invite Link:</b>\n" .
                       "https://t.me/{$bot_username}?start={$ref_code}\n\n" .
                       "📊 <b>Your Stats:</b>\n" .
                       "• Referrals: <b>{$users[$chat_id]['referrals']}</b>\n" .
                       "• Earnings from referrals: <b>" . ($users[$chat_id]['referrals'] * 50) . "</b> points\n\n" .
                       "✨ <b>Bonus:</b> 50 points per referral!\n" .
                       "📤 Share your link with friends to earn more!";
                $answer_text = "Referral link generated";
                break;
                
            case 'withdraw':
                $min_withdrawal = 100;
                $balance = $users[$chat_id]['balance'] ?? 0;
                
                if ($balance < $min_withdrawal) {
                    $needed = $min_withdrawal - $balance;
                    $msg = "🏧 <b>Withdrawal</b>\n\n" .
                           "❌ <b>Insufficient Balance</b>\n\n" .
                           "Minimum withdrawal: <b>$min_withdrawal points</b>\n" .
                           "Your balance: <b>$balance points</b>\n" .
                           "You need <b>$needed more points</b> to withdraw.\n\n" .
                           "💰 Keep earning to reach the minimum!";
                    $answer_text = "Need $needed more points";
                } else {
                    $amount = $balance;
                    $users[$chat_id]['balance'] = 0;
                    
                    // Log withdrawal request
                    logError("Withdrawal request from chat $chat_id: $amount points");
                    
                    $msg = "✅ <b>Withdrawal Request Submitted!</b>\n\n" .
                           "💰 Amount: <b>$amount points</b>\n" .
                           "📊 New balance: <b>0 points</b>\n\n" .
                           "⏳ Our team will process your request within 24-48 hours.\n" .
                           "📧 You'll be contacted via Telegram for payment details.\n\n" .
                           "Thank you for using our bot!";
                    $answer_text = "Withdrawal requested: $amount points";
                }
                break;
                
            case 'help':
                $msg = "❓ <b>Help & Commands</b>\n\n" .
                       "📌 <b>How to Earn:</b>\n" .
                       "• Click '💰 Earn' every 60 seconds for 10 points\n" .
                       "• Refer friends (50 points per referral)\n\n" .
                       "📌 <b>Commands:</b>\n" .
                       "• /start - Welcome message & referral code\n" .
                       "• Click buttons below to navigate\n\n" .
                       "📌 <b>Withdrawal:</b>\n" .
                       "• Minimum: 100 points\n" .
                       "• Processing time: 24-48 hours\n\n" .
                       "📌 <b>Support:</b>\n" .
                       "• Contact @admin for help\n" .
                       "• Report bugs in @support_channel\n\n" .
                       "🎉 Happy earning!";
                $answer_text = "Help menu opened";
                break;
                
            default:
                $msg = "Unknown command. Please use the buttons below.";
                $answer_text = "Unknown command";
        }
        
        // Send message
        if (!empty($msg)) {
            sendMessage($chat_id, $msg, getMainKeyboard());
        }
        
        // Answer callback query
        if (!empty($callback_id)) {
            answerCallbackQuery($callback_id, $answer_text);
        }
    }
    
    // Save users data
    saveUsers($users);
}

/**
 * Set webhook for the bot
 * 
 * @return string Result message
 */
function setWebhook() {
    try {
        // Get the current URL
        $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://';
        $host = $_SERVER['HTTP_HOST'];
        $url = $protocol . $host . '/index.php';
        
        // Set webhook
        $params = [
            'url' => $url,
            'allowed_updates' => json_encode(['message', 'callback_query'])
        ];
        
        $webhook_url = API_URL . 'setWebhook?' . http_build_query($params);
        
        $context = stream_context_create([
            'http' => ['timeout' => 30]
        ]);
        
        $response = @file_get_contents($webhook_url, false, $context);
        
        if ($response === false) {
            return "Failed to set webhook";
        }
        
        $data = json_decode($response, true);
        
        if ($data['ok'] ?? false) {
            logError("Webhook set successfully to: $url");
            return "Webhook set successfully to: $url";
        } else {
            $desc = $data['description'] ?? 'Unknown error';
            logError("Webhook set failed: $desc");
            return "Webhook set failed: $desc";
        }
    } catch (Exception $e) {
        logError("Webhook set exception: " . $e->getMessage());
        return "Error: " . $e->getMessage();
    }
}

/**
 * Get webhook info
 * 
 * @return array Webhook information
 */
function getWebhookInfo() {
    try {
        $url = API_URL . 'getWebhookInfo';
        $response = @file_get_contents($url);
        
        if ($response === false) {
            return ['error' => 'Failed to get webhook info'];
        }
        
        $data = json_decode($response, true);
        
        if ($data['ok'] ?? false) {
            return $data['result'];
        } else {
            return ['error' => $data['description'] ?? 'Unknown error'];
        }
    } catch (Exception $e) {
        logError("Get webhook info failed: " . $e->getMessage());
        return ['error' => $e->getMessage()];
    }
}

/**
 * Delete webhook
 * 
 * @return string Result message
 */
function deleteWebhook() {
    try {
        $url = API_URL . 'deleteWebhook';
        $response = @file_get_contents($url);
        
        if ($response === false) {
            return "Failed to delete webhook";
        }
        
        $data = json_decode($response, true);
        
        if ($data['ok'] ?? false) {
            logError("Webhook deleted successfully");
            return "Webhook deleted successfully";
        } else {
            return "Delete failed: " . ($data['description'] ?? 'Unknown error');
        }
    } catch (Exception $e) {
        logError("Delete webhook failed: " . $e->getMessage());
        return "Error: " . $e->getMessage();
    }
}

/**
 * Display status page
 * 
 * @return void
 */
function showStatusPage() {
    $bot_token_preview = substr(BOT_TOKEN, 0, 10) . '...' . substr(BOT_TOKEN, -5);
    $users = loadUsers();
    $user_count = count($users);
    $webhook_info = getWebhookInfo();
    
    // Calculate total earnings
    $total_earnings = 0;
    foreach ($users as $user) {
        $total_earnings += $user['balance'] ?? 0;
    }
    
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Telegram Bot Status</title>
        <style>
            body {
                font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, sans-serif;
                line-height: 1.6;
                color: #333;
                max-width: 800px;
                margin: 0 auto;
                padding: 20px;
                background: #f5f5f5;
            }
            .container {
                background: white;
                border-radius: 10px;
                padding: 30px;
                box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            }
            h1 {
                color: #2c3e50;
                margin-top: 0;
                border-bottom: 2px solid #3498db;
                padding-bottom: 10px;
            }
            .status-card {
                background: #f8f9fa;
                border-left: 4px solid #3498db;
                padding: 15px;
                margin: 20px 0;
                border-radius: 0 5px 5px 0;
            }
            .stats-grid {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
                gap: 15px;
                margin: 20px 0;
            }
            .stat-item {
                background: #fff;
                padding: 15px;
                border-radius: 5px;
                box-shadow: 0 1px 3px rgba(0,0,0,0.1);
                text-align: center;
            }
            .stat-value {
                font-size: 24px;
                font-weight: bold;
                color: #3498db;
            }
            .stat-label {
                font-size: 14px;
                color: #7f8c8d;
                margin-top: 5px;
            }
            .button {
                display: inline-block;
                padding: 10px 20px;
                background: #3498db;
                color: white;
                text-decoration: none;
                border-radius: 5px;
                margin: 5px;
                border: none;
                cursor: pointer;
                font-size: 14px;
            }
            .button:hover {
                background: #2980b9;
            }
            .button.danger {
                background: #e74c3c;
            }
            .button.danger:hover {
                background: #c0392b;
            }
            .button.success {
                background: #27ae60;
            }
            .button.success:hover {
                background: #229954;
            }
            .info-box {
                background: #e1f5fe;
                border: 1px solid #4fc3f7;
                padding: 15px;
                border-radius: 5px;
                margin: 20px 0;
            }
            .error-box {
                background: #ffebee;
                border: 1px solid #ef5350;
                padding: 15px;
                border-radius: 5px;
                margin: 20px 0;
                color: #c62828;
            }
            .success-box {
                background: #e8f5e9;
                border: 1px solid #66bb6a;
                padding: 15px;
                border-radius: 5px;
                margin: 20px 0;
                color: #2e7d32;
            }
            pre {
                background: #2c3e50;
                color: #ecf0f1;
                padding: 10px;
                border-radius: 5px;
                overflow-x: auto;
            }
            .file-status {
                display: flex;
                align-items: center;
                margin: 10px 0;
            }
            .file-status .status {
                width: 10px;
                height: 10px;
                border-radius: 50%;
                margin-right: 10px;
            }
            .status.good { background: #27ae60; }
            .status.bad { background: #e74c3c; }
            .footer {
                margin-top: 30px;
                text-align: center;
                color: #7f8c8d;
                font-size: 12px;
            }
        </style>
    </head>
    <body>
        <div class="container">
            <h1>🤖 Telegram Bot Status</h1>
            
            <div class="status-card">
                <strong>Bot Token:</strong> <?php echo htmlspecialchars($bot_token_preview); ?><br>
                <strong>Status:</strong> 
                <?php if (isset($webhook_info['url']) && !empty($webhook_info['url'])): ?>
                    <span style="color: #27ae60;">✅ Webhook Active</span><br>
                    <strong>Webhook URL:</strong> <?php echo htmlspecialchars($webhook_info['url']); ?><br>
                    <strong>Pending Updates:</strong> <?php echo $webhook_info['pending_update_count'] ?? 0; ?>
                <?php else: ?>
                    <span style="color: #e74c3c;">❌ Webhook Not Set</span>
                <?php endif; ?>
            </div>
            
            <div class="stats-grid">
                <div class="stat-item">
                    <div class="stat-value"><?php echo number_format($user_count); ?></div>
                    <div class="stat-label">Total Users</div>
                </div>
                <div class="stat-item">
                    <div class="stat-value"><?php echo number_format($total_earnings); ?></div>
                    <div class="stat-label">Total Points</div>
                </div>
                <div class="stat-item">
                    <div class="stat-value"><?php echo date('Y-m-d'); ?></div>
                    <div class="stat-label">Current Date</div>
                </div>
            </div>
            
            <div class="info-box">
                <strong>📁 File Status:</strong>
                <div class="file-status">
                    <span class="status <?php echo file_exists(USERS_FILE) && is_writable(USERS_FILE) ? 'good' : 'bad'; ?>"></span>
                    users.json: <?php echo file_exists(USERS_FILE) ? (is_writable(USERS_FILE) ? 'Writable' : 'Not writable') : 'Missing'; ?>
                </div>
                <div class="file-status">
                    <span class="status <?php echo file_exists(ERROR_LOG) && is_writable(ERROR_LOG) ? 'good' : 'bad'; ?>"></span>
                    error.log: <?php echo file_exists(ERROR_LOG) ? (is_writable(ERROR_LOG) ? 'Writable' : 'Not writable') : 'Missing'; ?>
                </div>
            </div>
            
            <div style="text-align: center; margin: 30px 0;">
                <a href="?action=setup_webhook" class="button success">🔧 Setup Webhook</a>
                <a href="?action=webhook_info" class="button">📋 Webhook Info</a>
                <a href="?action=delete_webhook" class="button danger" onclick="return confirm('Are you sure you want to delete the webhook?')">🗑️ Delete Webhook</a>
                <a href="?action=test_message" class="button">📨 Test Message</a>
            </div>
            
            <?php
            // Handle actions
            if (isset($_GET['action'])) {
                echo '<hr>';
                $action = $_GET['action'];
                
                if ($action === 'setup_webhook') {
                    $result = setWebhook();
                    echo '<div class="success-box">✅ ' . htmlspecialchars($result) . '</div>';
                } elseif ($action === 'webhook_info') {
                    echo '<h3>Webhook Information:</h3>';
                    echo '<pre>' . htmlspecialchars(print_r($webhook_info, true)) . '</pre>';
                } elseif ($action === 'delete_webhook') {
                    $result = deleteWebhook();
                    echo '<div class="success-box">✅ ' . htmlspecialchars($result) . '</div>';
                } elseif ($action === 'test_message') {
                    echo '<div class="info-box">';
                    echo 'To test the bot, simply send a message to your bot on Telegram.<br>';
                    echo 'Your bot username: @' . htmlspecialchars(getBotUsername());
                    echo '</div>';
                }
            }
            ?>
            
            <div class="footer">
                Telegram Bot | Running on Render.com | PHP <?php echo phpversion(); ?>
            </div>
        </div>
    </body>
    </html>
    <?php
}

// ==================== MAIN EXECUTION ====================

// Handle incoming webhook updates
$content = file_get_contents("php://input");

if (!empty($content)) {
    // This is a webhook update from Telegram
    $update = json_decode($content, true);
    
    if ($update && is_array($update)) {
        // Log incoming update (without sensitive data)
        logError("Received update: " . json_encode(['update_id' => $update['update_id'] ?? 'unknown']));
        
        try {
            processUpdate($update);
            http_response_code(200);
            echo "OK";
        } catch (Exception $e) {
            logError("Fatal error processing update: " . $e->getMessage());
            http_response_code(500);
            echo "Error: " . $e->getMessage();
        }
    } else {
        // Invalid JSON
        logError("Invalid webhook data received");
        http_response_code(400);
        echo "Invalid request";
    }
} else {
    // No input - show status page
    showStatusPage();
}
?>