<?php
// Bot configuration
$bot_token = getenv('BOT_TOKEN') ?: 'Place_Your_Token_Here';
define('BOT_TOKEN', $bot_token);
define('API_URL', 'https://api.telegram.org/bot' . BOT_TOKEN . '/');
define('USERS_FILE', 'users.json');
define('ERROR_LOG', 'error.log');

// Ensure files exist and have proper permissions
if (!file_exists(USERS_FILE)) {
    file_put_contents(USERS_FILE, json_encode([]));
    chmod(USERS_FILE, 0666);
}
if (!file_exists(ERROR_LOG)) {
    file_put_contents(ERROR_LOG, '');
    chmod(ERROR_LOG, 0666);
}

// Error logging
function logError($message) {
    $timestamp = date('Y-m-d H:i:s');
    file_put_contents(ERROR_LOG, "[$timestamp] $message\n", FILE_APPEND);
}

// Data management
function loadUsers() {
    try {
        if (!file_exists(USERS_FILE)) {
            file_put_contents(USERS_FILE, json_encode([]));
        }
        $data = file_get_contents(USERS_FILE);
        return json_decode($data, true) ?: [];
    } catch (Exception $e) {
        logError("Load users failed: " . $e->getMessage());
        return [];
    }
}

function saveUsers($users) {
    try {
        file_put_contents(USERS_FILE, json_encode($users, JSON_PRETTY_PRINT));
        return true;
    } catch (Exception $e) {
        logError("Save users failed: " . $e->getMessage());
        return false;
    }
}

// Set or delete webhook
function setWebhook($url) {
    try {
        $result = file_get_contents(API_URL . 'setWebhook?url=' . urlencode($url));
        return json_decode($result, true);
    } catch (Exception $e) {
        logError("Set webhook failed: " . $e->getMessage());
        return false;
    }
}

function deleteWebhook() {
    try {
        $result = file_get_contents(API_URL . 'deleteWebhook');
        return json_decode($result, true);
    } catch (Exception $e) {
        logError("Delete webhook failed: " . $e->getMessage());
        return false;
    }
}

// Message sending with inline keyboard
function sendMessage($chat_id, $text, $keyboard = null) {
    try {
        $params = [
            'chat_id' => $chat_id,
            'text' => $text,
            'parse_mode' => 'HTML'
        ];
        
        if ($keyboard) {
            $params['reply_markup'] = json_encode([
                'inline_keyboard' => $keyboard
            ]);
        }
        
        $url = API_URL . 'sendMessage?' . http_build_query($params);
        file_get_contents($url);
        return true;
    } catch (Exception $e) {
        logError("Send message failed: " . $e->getMessage());
        return false;
    }
}

// Answer callback query (to remove loading state)
function answerCallbackQuery($callback_query_id, $text = null) {
    try {
        $params = [
            'callback_query_id' => $callback_query_id
        ];
        
        if ($text) {
            $params['text'] = $text;
        }
        
        $url = API_URL . 'answerCallbackQuery?' . http_build_query($params);
        file_get_contents($url);
        return true;
    } catch (Exception $e) {
        logError("Answer callback query failed: " . $e->getMessage());
        return false;
    }
}

// Main keyboard
function getMainKeyboard() {
    return [
        [['text' => '💰 Earn', 'callback_data' => 'earn'], ['text' => '💳 Balance', 'callback_data' => 'balance']],
        [['text' => '🏆 Leaderboard', 'callback_data' => 'leaderboard'], ['text' => '👥 Referrals', 'callback_data' => 'referrals']],
        [['text' => '🏧 Withdraw', 'callback_data' => 'withdraw'], ['text' => '❓ Help', 'callback_data' => 'help']]
    ];
}

// Process commands and callbacks
function processUpdate($update) {
    $users = loadUsers();
    
    if (isset($update['message'])) {
        $chat_id = $update['message']['chat']['id'];
        $text = trim($update['message']['text'] ?? '');
        
        // Create new user if doesn't exist
        if (!isset($users[$chat_id])) {
            $users[$chat_id] = [
                'balance' => 0,
                'last_earn' => 0,
                'referrals' => 0,
                'ref_code' => substr(md5($chat_id . time()), 0, 8),
                'referred_by' => null
            ];
        }
        
        if (strpos($text, '/start') === 0) {
            $ref = explode(' ', $text)[1] ?? null;
            if ($ref && !$users[$chat_id]['referred_by']) {
                foreach ($users as $id => $user) {
                    if ($user['ref_code'] === $ref && $id != $chat_id) {
                        $users[$chat_id]['referred_by'] = $id;
                        $users[$id]['referrals']++;
                        $users[$id]['balance'] += 50; // Referral bonus
                        sendMessage($id, "🎉 New referral! +50 points bonus!");
                        break;
                    }
                }
            }
            
            $msg = "Welcome to Earning Bot!\nEarn points, invite friends, and withdraw your earnings!\nYour referral code: <b>{$users[$chat_id]['ref_code']}</b>";
            sendMessage($chat_id, $msg, getMainKeyboard());
        }
        
    } elseif (isset($update['callback_query'])) {
        $callback_query = $update['callback_query'];
        $chat_id = $callback_query['message']['chat']['id'];
        $data = $callback_query['data'];
        $callback_query_id = $callback_query['id'];
        
        // Answer callback query immediately
        answerCallbackQuery($callback_query_id);
        
        if (!isset($users[$chat_id])) {
            $users[$chat_id] = [
                'balance' => 0,
                'last_earn' => 0,
                'referrals' => 0,
                'ref_code' => substr(md5($chat_id . time()), 0, 8),
                'referred_by' => null
            ];
        }
        
        switch ($data) {
            case 'earn':
                $time_diff = time() - $users[$chat_id]['last_earn'];
                if ($time_diff < 60) {
                    $remaining = 60 - $time_diff;
                    $msg = "⏳ Please wait $remaining seconds before earning again!";
                } else {
                    $earn = 10;
                    $users[$chat_id]['balance'] += $earn;
                    $users[$chat_id]['last_earn'] = time();
                    $msg = "✅ You earned $earn points!\nNew balance: {$users[$chat_id]['balance']}";
                }
                break;
                
            case 'balance':
                $msg = "💳 Your Balance\nPoints: {$users[$chat_id]['balance']}\nReferrals: {$users[$chat_id]['referrals']}";
                break;
                
            case 'leaderboard':
                $sorted = array_column($users, 'balance');
                arsort($sorted);
                $top = array_slice($sorted, 0, 5, true);
                $msg = "🏆 Top Earners\n";
                $i = 1;
                foreach ($top as $id => $bal) {
                    $msg .= "$i. User $id: $bal points\n";
                    $i++;
                }
                break;
                
            case 'referrals':
                $msg = "👥 Referral System\nYour code: <b>{$users[$chat_id]['ref_code']}</b>\nReferrals: {$users[$chat_id]['referrals']}\nInvite link: t.me/" . BOT_TOKEN . "?start={$users[$chat_id]['ref_code']}\n50 points per referral!";
                break;
                
            case 'withdraw':
                $min = 100;
                if ($users[$chat_id]['balance'] < $min) {
                    $msg = "🏧 Withdrawal\nMinimum: $min points\nYour balance: {$users[$chat_id]['balance']}\nNeed " . ($min - $users[$chat_id]['balance']) . " more points!";
                } else {
                    $amount = $users[$chat_id]['balance'];
                    $users[$chat_id]['balance'] = 0;
                    $msg = "🏧 Withdrawal of $amount points requested!\nOur team will process it soon.";
                }
                break;
                
            case 'help':
                $msg = "❓ Help\n💰 Earn: Get 10 points/min\n👥 Refer: 50 points/ref\n🏧 Withdraw: Min 100 points\nUse buttons below to navigate!";
                break;
                
            default:
                $msg = "Unknown command. Please use the buttons below.";
                break;
        }
        
        sendMessage($chat_id, $msg, getMainKeyboard());
    }
    
    saveUsers($users);
}

// Handle webhook request
function handleWebhook() {
    $content = file_get_contents("php://input");
    $update = json_decode($content, true);
    
    if ($update) {
        processUpdate($update);
    }
    
    // Respond to Telegram
    http_response_code(200);
    echo "OK";
}

// Admin endpoints for webhook management
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $action = $_GET['action'] ?? '';
    
    switch ($action) {
        case 'set-webhook':
            $render_url = $_GET['url'] ?? ('https://' . $_SERVER['HTTP_HOST'] . '/');
            $result = setWebhook($render_url);
            echo json_encode(['success' => $result['ok'] ?? false, 'result' => $result]);
            break;
            
        case 'delete-webhook':
            $result = deleteWebhook();
            echo json_encode(['success' => $result['ok'] ?? false, 'result' => $result]);
            break;
            
        case 'info':
            $info = [
                'bot_token_defined' => defined('BOT_TOKEN'),
                'bot_token_length' => strlen(BOT_TOKEN),
                'users_file_exists' => file_exists(USERS_FILE),
                'users_count' => count(loadUsers()),
                'error_log_exists' => file_exists(ERROR_LOG),
                'server_time' => date('Y-m-d H:i:s'),
                'webhook_info' => json_decode(@file_get_contents(API_URL . 'getWebhookInfo'), true)
            ];
            echo json_encode($info, JSON_PRETTY_PRINT);
            break;
            
        case 'test':
            // Test function - send a test message
            $test_chat_id = $_GET['chat_id'] ?? null;
            if ($test_chat_id) {
                $result = sendMessage($test_chat_id, "✅ Bot is working! Server time: " . date('Y-m-d H:i:s'), getMainKeyboard());
                echo json_encode(['success' => $result, 'message' => 'Test message sent']);
            } else {
                echo "Please provide chat_id parameter";
            }
            break;
            
        case 'stats':
            $users = loadUsers();
            $total_users = count($users);
            $total_balance = array_sum(array_column($users, 'balance'));
            $total_referrals = array_sum(array_column($users, 'referrals'));
            
            $stats = [
                'total_users' => $total_users,
                'total_balance' => $total_balance,
                'total_referrals' => $total_referrals,
                'average_balance' => $total_users > 0 ? round($total_balance / $total_users, 2) : 0
            ];
            echo json_encode($stats, JSON_PRETTY_PRINT);
            break;
            
        case 'view-users':
            // Admin view of users (password protected in production)
            $password = $_GET['password'] ?? '';
            if ($password === 'admin123') { // Change this in production!
                $users = loadUsers();
                echo "<pre>" . json_encode($users, JSON_PRETTY_PRINT) . "</pre>";
            } else {
                echo "Access denied";
            }
            break;
            
        default:
            echo "<!DOCTYPE html>
            <html lang='en'>
            <head>
                <meta charset='UTF-8'>
                <meta name='viewport' content='width=device-width, initial-scale=1.0'>
                <title>Telegram Bot Webhook</title>
                <style>
                    body {
                        font-family: Arial, sans-serif;
                        max-width: 800px;
                        margin: 0 auto;
                        padding: 20px;
                        background-color: #f5f5f5;
                    }
                    .container {
                        background-color: white;
                        padding: 30px;
                        border-radius: 10px;
                        box-shadow: 0 2px 10px rgba(0,0,0,0.1);
                    }
                    h1 {
                        color: #333;
                        border-bottom: 2px solid #007bff;
                        padding-bottom: 10px;
                    }
                    .status {
                        background-color: #e9f7ef;
                        border-left: 4px solid #28a745;
                        padding: 15px;
                        margin-bottom: 20px;
                    }
                    .btn {
                        display: inline-block;
                        padding: 10px 20px;
                        margin: 5px;
                        background-color: #007bff;
                        color: white;
                        text-decoration: none;
                        border-radius: 5px;
                        transition: background-color 0.3s;
                    }
                    .btn:hover {
                        background-color: #0056b3;
                    }
                    .btn-danger {
                        background-color: #dc3545;
                    }
                    .btn-danger:hover {
                        background-color: #c82333;
                    }
                    .btn-success {
                        background-color: #28a745;
                    }
                    .btn-success:hover {
                        background-color: #218838;
                    }
                    .endpoints {
                        margin-top: 30px;
                        background-color: #f8f9fa;
                        padding: 20px;
                        border-radius: 5px;
                    }
                    code {
                        background-color: #e9ecef;
                        padding: 2px 5px;
                        border-radius: 3px;
                        font-family: monospace;
                    }
                </style>
            </head>
            <body>
                <div class='container'>
                    <h1>🤖 Telegram Bot Webhook</h1>
                    
                    <div class='status'>
                        <strong>Status:</strong> Running ✅<br>
                        <strong>Server Time:</strong> " . date('Y-m-d H:i:s') . "<br>
                        <strong>Bot Token:</strong> " . (defined('BOT_TOKEN') ? 'Configured (' . substr(BOT_TOKEN, 0, 10) . '...)' : 'Not configured') . "<br>
                        <strong>Users File:</strong> " . (file_exists(USERS_FILE) ? 'Exists' : 'Missing') . "<br>
                        <strong>Error Log:</strong> " . (file_exists(ERROR_LOG) ? 'Exists' : 'Missing') . "
                    </div>
                    
                    <h2>Webhook Management</h2>
                    <a href='?action=set-webhook' class='btn btn-success'>Set Webhook</a>
                    <a href='?action=delete-webhook' class='btn btn-danger'>Delete Webhook</a>
                    
                    <h2>Bot Information</h2>
                    <a href='?action=info' class='btn'>Bot Info</a>
                    <a href='?action=stats' class='btn'>Statistics</a>
                    
                    <div class='endpoints'>
                        <h3>Available Endpoints:</h3>
                        <ul>
                            <li><code>GET /?action=set-webhook</code> - Set webhook URL</li>
                            <li><code>GET /?action=delete-webhook</code> - Delete webhook</li>
                            <li><code>GET /?action=info</code> - Bot information</li>
                            <li><code>GET /?action=stats</code> - User statistics</li>
                            <li><code>GET /?action=test&chat_id=YOUR_CHAT_ID</code> - Send test message</li>
                            <li><code>POST /</code> - Telegram webhook endpoint (used by Telegram)</li>
                        </ul>
                    </div>
                    
                    <div style='margin-top: 30px; padding-top: 20px; border-top: 1px solid #ddd;'>
                        <p><strong>Instructions:</strong></p>
                        <ol>
                            <li>Set your bot token as environment variable <code>BOT_TOKEN</code></li>
                            <li>Click 'Set Webhook' to configure Telegram to send updates here</li>
                            <li>Start your bot on Telegram by sending <code>/start</code></li>
                        </ol>
                    </div>
                </div>
            </body>
            </html>";
            break;
    }
} else {
    // Handle Telegram webhook POST requests
    handleWebhook();
}

// Function to clean up old error logs (optional)
function cleanupOldLogs($days = 7) {
    try {
        $log_content = file_get_contents(ERROR_LOG);
        $lines = explode("\n", $log_content);
        $current_time = time();
        $new_lines = [];
        
        foreach ($lines as $line) {
            if (empty(trim($line))) continue;
            
            // Extract timestamp from log line
            if (preg_match('/\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]/', $line, $matches)) {
                $log_time = strtotime($matches[1]);
                if ($current_time - $log_time <= ($days * 24 * 60 * 60)) {
                    $new_lines[] = $line;
                }
            } else {
                $new_lines[] = $line;
            }
        }
        
        file_put_contents(ERROR_LOG, implode("\n", $new_lines));
    } catch (Exception $e) {
        // Silently fail - this is just cleanup
    }
}

// Run cleanup once per day
$last_cleanup_file = 'last_cleanup.txt';
$last_cleanup_time = file_exists($last_cleanup_file) ? (int)file_get_contents($last_cleanup_file) : 0;
if (time() - $last_cleanup_time > 86400) { // 24 hours
    cleanupOldLogs(7);
    file_put_contents($last_cleanup_file, time());
}
?>