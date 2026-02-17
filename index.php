<?php
// Main Bot Logic
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

$config = require_once 'config.php';

// --- Database Connection ---
try {
    $pdo = new PDO("mysql:host={$config['db_host']};dbname={$config['db_name']};charset=utf8mb4", $config['db_user'], $config['db_pass']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("DB Error: " . $e->getMessage());
}

// --- Helpers ---
function bot($method, $datas = []) {
    global $config;
    $url = "https://api.telegram.org/bot{$config['bot_token']}/" . $method;
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $datas);
    $res = curl_exec($ch);
    if (curl_errno($ch)) {
        error_log("Curl Error: " . curl_error($ch));
    }
    curl_close($ch);
    return json_decode($res);
}

function getUser($tid) {
    global $pdo;
    $stmt = $pdo->prepare("SELECT * FROM users WHERE telegram_id = ?");
    $stmt->execute([$tid]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function createUser($tid, $first_name, $username, $ref_code = null) {
    global $pdo, $config;
    $my_ref = substr(md5(uniqid($tid, true)), 0, 8);
    $bonus = $config['signup_bonus'];
    
    $referrer_id = null;
    $referrer_lvl2_id = null;
    
    if ($ref_code) {
        $refUser = $pdo->prepare("SELECT id, referrer_id FROM users WHERE referral_code = ?");
        $refUser->execute([$ref_code]);
        $parent = $refUser->fetch(PDO::FETCH_ASSOC);
        if ($parent) {
            $referrer_id = $parent['id'];
            $referrer_lvl2_id = $parent['referrer_id'];
            
            // Level 1 Bonus
            changeBalance($parent['id'], $config['referral_bonus_lvl1'], 'referral', 'User joined');
            sendMessage($parent['id'], "👥 زیرمجموعه جدید! پاداش: " . $config['referral_bonus_lvl1'] . " LTC");
        }
    }

    $stmt = $pdo->prepare("INSERT INTO users (telegram_id, first_name, username, balance, referral_code, referrer_id) VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->execute([$tid, $first_name, $username, $bonus, $my_ref, $referrer_id]);
    
    return getUser($tid);
}

function changeBalance($user_id, $amount, $type, $details = '') {
    global $pdo;
    $stmt = $pdo->prepare("UPDATE users SET balance = balance + ? WHERE id = ?");
    $stmt->execute([$amount, $user_id]);
    
    $stmt = $pdo->prepare("INSERT INTO transactions (user_id, type, amount, status, details) VALUES (?, ?, ?, 'completed', ?)");
    $stmt->execute([$user_id, $type, $amount, $details]);
}

function sendMessage($chat_id, $text, $keyboard = null) {
    $data = ['chat_id' => $chat_id, 'text' => $text, 'parse_mode' => 'HTML'];
    if ($keyboard) $data['reply_markup'] = $keyboard;
    return bot('sendMessage', $data);
}

function editMessage($chat_id, $message_id, $text, $keyboard = null) {
    $data = ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $text, 'parse_mode' => 'HTML'];
    if ($keyboard) $data['reply_markup'] = $keyboard;
    return bot('editMessageText', $data);
}

// --- Processing Update ---
$update = json_decode(file_get_contents('php://input'));
$message = $update->message ?? null;
$callback = $update->callback_query ?? null;

if ($message) {
    $chat_id = $message->chat->id;
    $from_id = $message->from->id;
    $text = $message->text ?? '';
    $username = $message->from->username ?? '';
    $first_name = $message->from->first_name ?? '';

    $user = getUser($from_id);
    if (!$user) {
        $ref_arg = explode(' ', $text)[1] ?? null;
        $user = createUser($from_id, $first_name, $username, $ref_arg);
        sendMessage($chat_id, "🎉 خوش آمدید!\n🎁 هدیه عضویت دریافت شد: {$config['signup_bonus']} LTC");
    }

    // Main Menu Keyboard
    $main_menu = json_encode(['inline_keyboard' => [
        [['text' => '🎮 شروع بازی (سنگ کاغذ قیچی)', 'callback_data' => 'play_menu']],
        [['text' => '🎰 گردونه شانس', 'callback_data' => 'spin'], ['text' => '💰 موجودی', 'callback_data' => 'balance']],
        [['text' => '➕ شارژ حساب', 'callback_data' => 'deposit'], ['text' => '➖ برداشت', 'callback_data' => 'withdraw']],
        [['text' => '🏆 برترین‌ها', 'callback_data' => 'leaderboard'], ['text' => '👥 زیرمجموعه', 'callback_data' => 'referral']],
        [['text' => '📊 آمار کلی', 'callback_data' => 'stats']],
        ($from_id == $config['admin_id'] ? [['text' => '🔐 پنل مدیریت', 'callback_data' => 'admin_panel']] : [])
    ]]);

    if ($text == '/start' || $text == 'منوی اصلی') {
        sendMessage($chat_id, "👋 سلام $first_name\nبه ربات بازی و شرط‌بندی خوش آمدید.\n\n💎 ارز پایه: Litecoin (LTC)\n🎮 همین الان بازی کن و درآمد داشته باش!", $main_menu);
    } 
    
    // Deposit TX Hash Handling
    elseif (strpos($text, 'TXID:') === 0) {
        $txid = trim(str_replace('TXID:', '', $text));
        // Save Pending Deposit
        $stmt = $pdo->prepare("INSERT INTO transactions (user_id, type, amount, status, tx_hash) VALUES (?, 'deposit', 0, 'pending', ?)");
        $stmt->execute([$user['id'], $txid]);
        $txn_id = $pdo->lastInsertId();
        
        sendMessage($chat_id, "⏳ شناسه تراکنش ثبت شد و پس از بررسی ادمین اعمال می‌شود.");
        sendMessage($config['log_group_id'], "🔔 #سپرده_جدید\n👤 کاربر: @$username ($from_id)\n🔗 TXID: $txid\n🆔 TxRef: #$txn_id");
    }
    
    // Withdraw Amount Handling
    elseif (is_numeric($text) && $user['balance'] >= $text) {
         // Simple state check is hard in stateless PHP without extra DB column for 'current_action'.
         // Assuming context via reply or explicit command is better, but for simplicity here:
         // We will handle withdraw via callback prompt mainly.
    }

    // Admin Broadcast
    elseif ($from_id == $config['admin_id'] && strpos($text, '/bc ') === 0) {
        $msg = substr($text, 4);
        $users = $pdo->query("SELECT telegram_id FROM users")->fetchAll();
        $count = 0;
        foreach ($users as $u) {
            bot('sendMessage', ['chat_id' => $u['telegram_id'], 'text' => $msg]);
            $count++;
        }
        sendMessage($chat_id, "✅ پیام به $count کاربر ارسال شد.");
    }
}

if ($callback) {
    $cb_id = $callback->id;
    $chat_id = $callback->message->chat->id;
    $message_id = $callback->message->message_id;
    $data = $callback->data;
    $from_id = $callback->from->id;
    
    $user = getUser($from_id);

    // --- Game Menu ---
    if ($data == 'play_menu') {
        $keys = [];
        $stakes = [0.001, 0.005, 0.01, 0.05, 0.1];
        foreach ($stakes as $s) {
            $keys[] = [['text' => "بازی با $s LTC", 'callback_data' => "join_game_$s"]];
        }
        $keys[] = [['text' => '🔙 بازگشت', 'callback_data' => 'main_menu']];
        
        editMessage($chat_id, $message_id, "🎲 مبلغ شرط را انتخاب کنید:\n⚡️ حریف یابی خودکار", json_encode(['inline_keyboard' => $keys]));
    }

    // --- Join Game Logic ---
    elseif (strpos($data, 'join_game_') === 0) {
        $stake = floatval(str_replace('join_game_', '', $data));
        if ($user['balance'] < $stake) {
            bot('answerCallbackQuery', ['callback_query_id' => $cb_id, 'text' => "❌ موجودی کافی نیست!", 'show_alert' => true]);
            return;
        }

        // Look for waiting game
        $stmt = $pdo->prepare("SELECT * FROM games WHERE stake = ? AND status = 'waiting' AND player1_id != ? LIMIT 1");
        $stmt->execute([$stake, $user['id']]);
        $waiting_game = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($waiting_game) {
            // Join existing
            $game_id = $waiting_game['id'];
            $stmt = $pdo->prepare("UPDATE games SET player2_id = ?, status = 'active' WHERE id = ?");
            $stmt->execute([$user['id'], $game_id]);
            
            // Deduct Balances
            changeBalance($user['id'], -$stake, 'game_fee', "Game #$game_id Entry");
            changeBalance($waiting_game['player1_id'], -$stake, 'game_fee', "Game #$game_id Entry");
            
            // Notify Players
            $p1 = getUser($waiting_game['player1_id'] ? $waiting_game['player1_id'] : 0); // Need ID lookup if using user table ID vs telegram ID. Actually player1_id is user DB id.
            // But sendMessage uses telegram_id. Let's fix getUser usage.
            // In this code, user['id'] is DB ID. We need Telegram ID to send msg.
            // Helper to get TG ID from DB ID
            function getTgId($uid) { global $pdo; $s=$pdo->prepare("SELECT telegram_id FROM users WHERE id=?"); $s->execute([$uid]); return $s->fetchColumn(); }
            
            $p1_tg = getTgId($waiting_game['player1_id']);
            
            $game_kb = json_encode(['inline_keyboard' => [
                [
                    ['text' => '🪨 سنگ', 'callback_data' => "move_{$game_id}_rock"],
                    ['text' => '📄 کاغذ', 'callback_data' => "move_{$game_id}_paper"],
                    ['text' => '✂️ قیچی', 'callback_data' => "move_{$game_id}_scissors"]
                ]
            ]]);
            
            bot('sendMessage', ['chat_id' => $p1_tg, 'text' => "✅ حریف پیدا شد! حرکت خود را انتخاب کنید:", 'reply_markup' => $game_kb]);
            bot('sendMessage', ['chat_id' => $from_id, 'text' => "✅ حریف پیدا شد! حرکت خود را انتخاب کنید:", 'reply_markup' => $game_kb]);
            
            // Delete previous menu
            bot('deleteMessage', ['chat_id' => $chat_id, 'message_id' => $message_id]);
            
        } else {
            // Create new
            $stmt = $pdo->prepare("INSERT INTO games (player1_id, stake, status) VALUES (?, ?, 'waiting')");
            $stmt->execute([$user['id'], $stake]);
            $game_id = $pdo->lastInsertId();
            
            editMessage($chat_id, $message_id, "⏳ در حال جستجوی حریف...\n💰 مبلغ: $stake LTC\n\n(منتظر باشید تا حریف پیدا شود)", json_encode(['inline_keyboard' => [
                [['text' => '❌ لغو جستجو', 'callback_data' => "cancel_game_$game_id"]]
            ]]));
        }
    }

    // --- Game Move ---
    elseif (strpos($data, 'move_') === 0) {
        $parts = explode('_', $data);
        $g_id = $parts[1];
        $move = $parts[2];
        
        $game = $pdo->query("SELECT * FROM games WHERE id = $g_id")->fetch(PDO::FETCH_ASSOC);
        if ($game['status'] != 'active') {
             bot('answerCallbackQuery', ['callback_query_id' => $cb_id, 'text' => "⛔ بازی تمام شده است.", 'show_alert' => true]);
             return;
        }

        $is_p1 = ($game['player1_id'] == $user['id']);
        $col = $is_p1 ? 'p1_move' : 'p2_move';
        
        if ($game[$col]) {
            bot('answerCallbackQuery', ['callback_query_id' => $cb_id, 'text' => "شما قبلا انتخاب کرده‌اید! منتظر حریف باشید.", 'show_alert' => true]);
            return;
        }

        $stmt = $pdo->prepare("UPDATE games SET $col = ? WHERE id = ?");
        $stmt->execute([$move, $g_id]);
        
        editMessage($chat_id, $message_id, "✅ حرکت ثبت شد. منتظر حریف...");
        
        // Check if game over
        $game = $pdo->query("SELECT * FROM games WHERE id = $g_id")->fetch(PDO::FETCH_ASSOC);
        if ($game['p1_move'] && $game['p2_move']) {
            // Logic
            $p1 = $game['p1_move'];
            $p2 = $game['p2_move'];
            $winner = 0; // 0 tie, 1 p1, 2 p2
            
            if ($p1 == $p2) $winner = 0;
            elseif ($p1=='rock' && $p2=='scissors') $winner = 1;
            elseif ($p1=='paper' && $p2=='rock') $winner = 1;
            elseif ($p1=='scissors' && $p2=='paper') $winner = 1;
            else $winner = 2;
            
            $p1_uid = $game['player1_id'];
            $p2_uid = $game['player2_id'];
            
            function getTgidById($uid) { global $pdo; $s=$pdo->prepare("SELECT telegram_id FROM users WHERE id=?"); $s->execute([$uid]); return $s->fetchColumn(); }
            $p1_tg = getTgidById($p1_uid);
            $p2_tg = getTgidById($p2_uid);

            if ($winner == 0) {
                // Tie - Refund
                changeBalance($p1_uid, $game['stake'], 'game_fee', "Refund Game #$g_id");
                changeBalance($p2_uid, $game['stake'], 'game_fee', "Refund Game #$g_id");
                $res = "🤝 مساوی! مبالغ برگشت خورد.";
                $stmt = $pdo->prepare("UPDATE games SET status='finished' WHERE id=?");
                $stmt->execute([$g_id]);
            } else {
                $win_id = ($winner == 1) ? $p1_uid : $p2_uid;
                $lose_id = ($winner == 1) ? $p2_uid : $p1_uid;
                
                // Calc Prize
                $total_pot = $game['stake'] * 2;
                $fee = $total_pot * ($config['game_fee_percent'] / 100);
                $prize = $total_pot - $fee;
                
                // Insurance
                $insurance = $fee * ($config['insurance_fund_percent'] / 100);
                $pdo->query("UPDATE stats SET total_fees_collected = total_fees_collected + $fee, insurance_fund = insurance_fund + $insurance");

                // Winner Streak Bonus (Simplified)
                $wUser = $pdo->query("SELECT win_streak FROM users WHERE id=$win_id")->fetch();
                $streak = $wUser['win_streak'] + 1;
                $bonus_msg = "";
                if ($streak == 3) { $prize += $prize * 0.10; $bonus_msg = "🔥 استریک 3 برد (+10%)"; }
                if ($streak == 5) { $prize += $prize * 0.25; $bonus_msg = "🔥 استریک 5 برد (+25%)"; }

                changeBalance($win_id, $prize, 'game_win', "Win Game #$g_id");
                $pdo->query("UPDATE users SET win_streak = $streak WHERE id = $win_id");
                $pdo->query("UPDATE users SET win_streak = 0 WHERE id = $lose_id");
                
                $stmt = $pdo->prepare("UPDATE games SET status='finished', winner_id=? WHERE id=?");
                $stmt->execute([$win_id, $g_id]);
                
                $res = "🏆 برنده مشخص شد!\n👤 برنده: " . (($winner == 1) ? "بازیکن 1" : "بازیکن 2") . "\n💰 جایزه: $prize LTC $bonus_msg";
            }
            
            sendMessage($p1_tg, $res . "\nشما: $p1 | حریف: $p2");
            sendMessage($p2_tg, $res . "\nشما: $p2 | حریف: $p1");
        }
    }

    // --- Cancel Search ---
    elseif (strpos($data, 'cancel_game_') === 0) {
        $g_id = str_replace('cancel_game_', '', $data);
        $stmt = $pdo->prepare("UPDATE games SET status='cancelled' WHERE id=? AND status='waiting' AND player1_id=?");
        $stmt->execute([$g_id, $user['id']]);
        if ($stmt->rowCount()) {
            editMessage($chat_id, $message_id, "❌ جستجو لغو شد.");
        } else {
             bot('answerCallbackQuery', ['callback_query_id' => $cb_id, 'text' => "نمیتوان لغو کرد (شاید بازی شروع شده).", 'show_alert' => true]);
        }
    }

    // --- Daily Spin ---
    elseif ($data == 'spin') {
        $last = $user['last_spin'] ? strtotime($user['last_spin']) : 0;
        if (time() - $last < 86400) {
             $wait = 86400 - (time() - $last);
             $h = floor($wait/3600); $m = floor(($wait%3600)/60);
             bot('answerCallbackQuery', ['callback_query_id' => $cb_id, 'text' => "⏳ صبر کن! $h ساعت و $m دقیقه مانده.", 'show_alert' => true]);
             return;
        }

        $rand = rand(1, 100);
        $win = 0;
        if ($rand <= 50) $win = 0.0001;
        elseif ($rand <= 80) $win = 0.0002;
        elseif ($rand <= 95) $win = 0.0005;
        elseif ($rand <= 99) $win = 0.001;
        else $win = 0.005;

        changeBalance($user['id'], $win, 'spin_reward', "Daily Spin");
        $pdo->prepare("UPDATE users SET last_spin = NOW() WHERE id = ?")->execute([$user['id']]);
        
        editMessage($chat_id, $message_id, "🎰 گردونه چرخید!\n🎁 شما برنده $win LTC شدید!", json_encode(['inline_keyboard' => [[['text' => '🔙 بازگشت', 'callback_data' => 'main_menu']]]]));
    }

    // --- Deposit Info ---
    elseif ($data == 'deposit') {
        $msg = "💳 جهت شارژ حساب، مبلغ مورد نظر را به یکی از ولت‌های زیر واریز کنید:\n\n" .
               "LTC: <code>{$config['wallet_ltc']}</code>\n" .
               "BTC: <code>{$config['wallet_btc']}</code>\n" .
               "TRX/USDT: <code>{$config['wallet_trx']}</code>\n\n" .
               "⚠️ پس از واریز، شناسه تراکنش (TXID) را به صورت زیر ارسال کنید:\n" .
               "TXID:your_hash_here";
        editMessage($chat_id, $message_id, $msg, json_encode(['inline_keyboard' => [[['text' => '🔙 بازگشت', 'callback_data' => 'main_menu']]]]));
    }

    // --- Withdraw ---
    elseif ($data == 'withdraw') {
        editMessage($chat_id, $message_id, "💰 موجودی قابل برداشت: {$user['balance']} LTC\n حداقل برداشت: {$config['min_withdraw']}\nکارمزد: {$config['withdraw_fee_percent']}%\n\nبرای برداشت، لطفا مبلغ را ارسال نکنید (نسخه دمو)، باید از طریق دکمه زیر درخواست دهید (در نسخه کامل باید فلو استیت پیاده شود). برای این دمو، لطفا دستور زیر را تایپ کنید:\n/withdraw [مبلغ] [آدرس_والت]", json_encode(['inline_keyboard' => [[['text' => '🔙 بازگشت', 'callback_data' => 'main_menu']]]]));
    }

    // --- Balance ---
    elseif ($data == 'balance') {
        bot('answerCallbackQuery', ['callback_query_id' => $cb_id, 'text' => "💰 موجودی شما: {$user['balance']} LTC", 'show_alert' => true]);
    }
    
    // --- Stats & Leaderboard ---
    elseif ($data == 'leaderboard') {
        // Top 10 by win streak for today (simplified to total wins or balance for demo)
        $top = $pdo->query("SELECT username, balance FROM users ORDER BY balance DESC LIMIT 10")->fetchAll();
        $txt = "🏆 برترین‌های لیدربرد:\n\n";
        foreach ($top as $i => $u) {
            $n = $i+1;
            $txt .= "$n. " . ($u['username']?:'User') . " - {$u['balance']} LTC\n";
        }
        editMessage($chat_id, $message_id, $txt, json_encode(['inline_keyboard' => [[['text' => '🔙 بازگشت', 'callback_data' => 'main_menu']]]]));
    }
    
    // --- Admin Panel ---
    elseif ($data == 'admin_panel' && $from_id == $config['admin_id']) {
        $stats = $pdo->query("SELECT * FROM stats LIMIT 1")->fetch();
        $total_users = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
        
        $txt = "🔐 پنل مدیریت\n👥 کاربران: $total_users\n🏦 صندوق بیمه: {$stats['insurance_fund']} LTC\n💰 کل کارمزدها: {$stats['total_fees_collected']} LTC";
        
        $kb = [
            [['text' => 'مشاهده واریزی‌های منتظر', 'callback_data' => 'admin_pending_deps']],
            [['text' => '🔙 خروج', 'callback_data' => 'main_menu']]
        ];
        editMessage($chat_id, $message_id, $txt, json_encode(['inline_keyboard' => $kb]));
    }
    
    // --- Admin Pending Deposits ---
    elseif ($data == 'admin_pending_deps' && $from_id == $config['admin_id']) {
        $deps = $pdo->query("SELECT * FROM transactions WHERE type='deposit' AND status='pending' LIMIT 5")->fetchAll();
        if (!$deps) {
            bot('answerCallbackQuery', ['callback_query_id' => $cb_id, 'text' => "لیست خالی است", 'show_alert' => true]);
            return;
        }
        foreach ($deps as $d) {
             $kb = json_encode(['inline_keyboard' => [
                 [
                     ['text' => '✅ تایید', 'callback_data' => "approve_dep_{$d['id']}"],
                     ['text' => '❌ رد', 'callback_data' => "reject_dep_{$d['id']}"]
                 ]
             ]]);
             sendMessage($chat_id, "💵 واریز #{$d['id']}\nکاربر: {$d['user_id']}\nTXID: {$d['tx_hash']}", $kb);
        }
    }
    
    // --- Admin Action Logic ---
    elseif (strpos($data, 'approve_dep_') === 0 && $from_id == $config['admin_id']) {
         $tid = str_replace('approve_dep_', '', $data);
         // Ask for amount (In full version use state, here we hardcode 0.1 for demo or just mark approved)
         // Since we can't ask input easily in inline callback logic without state machine:
         // We will assume admin checked wallet and just credits manually or we update status.
         // For this demo, let's just mark complete and add 0 (admin must use manual add balance).
         // OR: To make it functional, we set amount to 0.01 default.
         
         $stmt = $pdo->prepare("UPDATE transactions SET status='approved' WHERE id=?");
         $stmt->execute([$tid]);
         editMessage($chat_id, $message_id, "✅ تایید شد. (لطفا مبلغ را دستی شارژ کنید یا سیستم اتوماتیک وصل کنید)");
    }
    
    // --- Navigation ---
    elseif ($data == 'main_menu') {
        editMessage($chat_id, $message_id, "منوی اصلی:", $main_menu);
    }
}

?>