<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once 'includes/db.php';
require_once 'includes/auth.php';

if (is_logged_in()) {
    header("Location: home.php");
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = isset($_POST['username']) ? trim($_POST['username']) : '';
    $password = isset($_POST['password']) ? $_POST['password'] : '';
    $remember = isset($_POST['remember']);

    if (login($username, $password, $remember)) {
        header("Location: home.php");
        exit;
    } else {
        $error = "Неверный логин или пароль";
    }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Вход</title>
<link rel="stylesheet" href="css/pm5-theme.css">

<style>
*{ box-sizing:border-box; }

body{
  margin:0;
  min-height:100vh;
  font-family: var(--font-display);
  background:
    radial-gradient(800px 500px at 15% 15%, rgba(182,255,59,.08), transparent 60%),
    radial-gradient(600px 400px at 85% 20%, rgba(0,180,255,.08), transparent 60%),
    linear-gradient(180deg, var(--bg0), var(--bg1));
  display:flex;
  align-items:center;
  justify-content:center;
  padding:20px;
  color:var(--text-main);
}

.login-card{
  width:100%;
  max-width:380px;
  padding:34px 28px;
  border-radius:18px;
  background:linear-gradient(180deg, rgba(14,22,37,.85), rgba(10,16,28,.85));
  border:1px solid var(--stroke);
  backdrop-filter: blur(16px);
  -webkit-backdrop-filter: blur(16px);
  box-shadow:0 30px 80px rgba(0,0,0,.6);
}

h2{
  margin:0 0 24px 0;
  text-align:center;
  font-size:20px;
  font-weight:700;
  letter-spacing:.4px;
}

.field{
  margin-bottom:14px;
}

.input{
  width:100%;
  padding:13px 14px;
  border-radius:14px;
  border:1px solid var(--stroke);
  background:rgba(5,10,18,.65);
  color:var(--text);
  font-size:14px;
  outline:none;
  transition:.15s ease;
}

.input::placeholder{
  color:rgba(143,163,199,.6);
}

.input:focus{
  border-color:rgba(182,255,59,.6);
  box-shadow:0 0 0 3px rgba(182,255,59,.15);
}

.remember{
  display:flex;
  align-items:center;
  gap:8px;
  margin:10px 0 18px;
  font-size:13px;
  color:var(--muted);
}

.remember input{
  width:16px;
  height:16px;
  accent-color:var(--lime);
}

button{
  width:100%;
  padding:13px;
  border-radius:14px;
  border:1px solid rgba(182,255,59,.4);
  background:linear-gradient(180deg, rgba(182,255,59,.25), rgba(182,255,59,.12));
  color:#EAF1FF;
  font-weight:700;
  letter-spacing:.4px;
  cursor:pointer;
  transition:.15s ease;
}

button:hover{
  transform:translateY(-1px);
  box-shadow:0 0 30px rgba(182,255,59,.15);
}

button:active{
  transform:translateY(0);
}

.error{
  margin-bottom:14px;
  padding:10px 12px;
  border-radius:12px;
  background:rgba(255,77,109,.08);
  border:1px solid rgba(255,77,109,.35);
  color:#FFD5DC;
  font-size:13px;
  text-align:center;
}

.switch-link{
  margin-top:18px;
  text-align:center;
  font-size:13px;
  color:var(--muted);
}

.switch-link a{
  color:var(--lime);
  text-decoration:none;
}

.switch-link a:hover{
  text-decoration:underline;
}

</style>
</head>
<body>

<div class="login-card">

  <h2>Вход в систему</h2>

  <?php if ($error): ?>
      <div class="error"><?php echo $error; ?></div>
  <?php endif; ?>

  <form method="POST" autocomplete="on">

      <div class="field">
          <input class="input" type="text" name="username" placeholder="Введите логин" required>
      </div>

      <div class="field">
          <input class="input" type="password" name="password" placeholder="Введите пароль" required>
      </div>

      <div class="remember">
          <input type="checkbox" name="remember" id="remember">
          <label for="remember">Запомнить меня</label>
      </div>

      <button type="submit">Войти</button>

  </form>

  <div class="switch-link">
      Нет аккаунта? <a href="register.php">Зарегистрироваться</a>
  </div>

</div>

</body>
</html>