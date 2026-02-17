<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>نصب کننده ربات</title>
    <style>body{font-family:Tahoma; padding:20px; background:#f0f0f0;} form{background:#fff; padding:20px; border-radius:8px; max-width:500px; margin:auto;} input{width:100%; padding:10px; margin:5px 0;} button{padding:10px 20px; background:green; color:#fff; border:none; cursor:pointer;}</style>
</head>
<body>
    <form method="post">
        <h2>نصب کننده ربات سنگ کاغذ قیچی</h2>
        <label>نام دیتابیس:</label>
        <input type="text" name="db_name" required>
        <label>یوزر دیتابیس:</label>
        <input type="text" name="db_user" required>
        <label>رمز دیتابیس:</label>
        <input type="text" name="db_pass">
        <label>توکن ربات:</label>
        <input type="text" name="token" value="8531317633:AAE8CEngHIdU2WW4isl-1TaCk8FG78oyFIs" required>
        <button type="submit" name="install">نصب و راه‌اندازی</button>
    </form>
</body>
</html>

<?php
if (isset($_POST['install'])) {
    $db_name = $_POST['db_name'];
    $db_user = $_POST['db_user'];
    $db_pass = $_POST['db_pass'];
    $token = $_POST['token'];

    // 1. Create Config
    $config_content = file_get_contents('config.php');
    // Replace placeholders if any, or just rely on defaults. 
    // For this demo, we assume user manually edits config or we overwrite specific lines.
    // Since the provided config.php has values, we will just update DB credentials here.
    
    $new_config = preg_replace(
        ["/db_name' => '.*'/", "/db_user' => '.*'/", "/db_pass' => '.*'/", "/bot_token' => '.*'/"],
        ["db_name' => '$db_name'", "db_user' => '$db_user'", "db_pass' => '$db_pass'", "bot_token' => '$token'"],
        $config_content
    );
    file_put_contents('config.php', $new_config);

    // 2. Import SQL
    try {
        $pdo = new PDO("mysql:host=localhost;dbname=$db_name", $db_user, $db_pass);
        $sql = file_get_contents('database.sql');
        $pdo->exec($sql);
        echo "<p style='color:green'>دیتابیس با موفقیت ایمپورت شد.</p>";
    } catch (Exception $e) {
        die("<p style='color:red'>خطا در دیتابیس: " . $e->getMessage() . "</p>");
    }

    // 3. Set Webhook
    $url = "https://" . $_SERVER['SERVER_NAME'] . str_replace('installer.php', 'index.php', $_SERVER['REQUEST_URI']);
    $res = file_get_contents("https://api.telegram.org/bot$token/setWebhook?url=$url");
    echo "<p>نتیجه وب‌هوک: $res</p>";
    echo "<h3>نصب تمام شد! فایل installer.php را حذف کنید.</h3>";
}
?>