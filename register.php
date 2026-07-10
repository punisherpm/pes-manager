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
$form_username = '';
$form_vk       = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form_username = trim(isset($_POST['username']) ? $_POST['username'] : '');
    $password      = isset($_POST['password']) ? $_POST['password'] : '';
    $confirm       = isset($_POST['confirm'])  ? $_POST['confirm']  : '';
    $form_vk       = trim(isset($_POST['vk_url']) ? $_POST['vk_url'] : '');

    // --- Антибот-проверки (невидимы для живого пользователя) ---
    $post_token = isset($_POST['form_token']) ? $_POST['form_token'] : '';
    $honeypot   = isset($_POST['website']) ? $_POST['website'] : '';

    $sess_token = isset($_SESSION['reg_token']) ? $_SESSION['reg_token'] : '';
    $sess_time  = isset($_SESSION['reg_time'])  ? (int)$_SESSION['reg_time']  : 0;

    if ($honeypot !== '' || $sess_token === '' || $post_token !== $sess_token) {
        // Заполненная ловушка или POST без выданной формы — бот. Ответ нейтральный.
        $error = 'Не удалось отправить форму. Обновите страницу и попробуйте ещё раз.';
    } elseif (time() - $sess_time < 5) {
        // Человек не заполняет 4 поля быстрее 5 секунд.
        $error = 'Форма отправлена слишком быстро. Попробуйте ещё раз.';
    } elseif ($form_username === '' || !preg_match('/^[A-Za-z0-9_.\-]{3,32}$/u', $form_username)) {
        $error = 'Логин: 3–32 символа, латиница/цифры/«_.-».';
    } elseif (strlen($password) < 6) {
        $error = 'Пароль должен содержать минимум 6 символов.';
    } elseif ($password !== $confirm) {
        $error = 'Пароли не совпадают.';
    } elseif ($form_vk === '' || !preg_match('~^(https?://)?(m\.)?vk\.com/[A-Za-z0-9_.\-]+/?$~i', $form_vk)) {
        $error = 'Укажите ссылку на ваш профиль ВКонтакте (например, vk.com/id123 или vk.com/nickname).';
    } else {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
        $stmt->execute(array($form_username));
        if ($stmt->fetch()) {
            $error = 'Пользователь с таким логином уже существует.';
        } else {
            // Соль в стиле vBulletin: случайные печатаемые символы.
            $salt = '';
            for ($i = 0; $i < 10; $i++) {
                $salt .= chr(mt_rand(33, 126));
            }
            $hash = md5(md5($password) . $salt);

            if (!preg_match('~^https?://~i', $form_vk)) $form_vk = 'https://' . $form_vk;

            $ins = $pdo->prepare("INSERT INTO users (username, password, salt, role, club_id, vk_url)
                                  VALUES (?, ?, ?, 'user', NULL, ?)");
            if ($ins->execute(array($form_username, $hash, $salt, $form_vk))) {
                // Одноразовый токен: повторный POST той же формы не пройдёт
                unset($_SESSION['reg_token'], $_SESSION['reg_time']);
                // Сразу входим под новым аккаунтом
                if (login($form_username, $password, false)) {
                    header("Location: home.php");
                    exit;
                }
                header("Location: index.php");
                exit;
            } else {
                $error = 'Не удалось создать аккаунт. Попробуйте позже.';
            }
        }
    }
}

// Новый токен на каждый показ формы
$_SESSION['reg_token'] = md5(uniqid(mt_rand(), true));
$_SESSION['reg_time']  = time();
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Регистрация</title>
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

.hint{
  margin:-8px 0 14px;
  font-size:12px;
  color:var(--muted);
}

.hp-field{
  position:absolute;
  left:-9999px;
  top:-9999px;
  height:0;
  overflow:hidden;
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

  <h2>Регистрация</h2>

  <?php if ($error): ?>
      <div class="error"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
  <?php endif; ?>

  <form method="POST" autocomplete="on">

      <div class="field">
          <input class="input" type="text" name="username" placeholder="Придумайте логин"
                 value="<?php echo htmlspecialchars($form_username, ENT_QUOTES, 'UTF-8'); ?>" required>
      </div>
      <div class="hint">3–32 символа: латиница, цифры, «_ . -»</div>

      <div class="field">
          <input class="input" type="password" name="password" placeholder="Придумайте пароль (мин. 6 символов)" autocomplete="new-password" required>
      </div>

      <div class="field">
          <input class="input" type="password" name="confirm" placeholder="Повторите пароль" autocomplete="new-password" required>
      </div>

      <div class="field">
          <input class="input" type="text" name="vk_url" placeholder="Ссылка ВКонтакте" required
                 value="<?php echo htmlspecialchars($form_vk, ENT_QUOTES, 'UTF-8'); ?>">
      </div>
      <div class="hint">По ней админ свяжется с вами для выдачи клуба</div>

      <!-- Ловушка для ботов: люди это поле не видят и не заполняют -->
      <div class="hp-field" aria-hidden="true">
          <input type="text" name="website" tabindex="-1" autocomplete="off">
      </div>

      <input type="hidden" name="form_token" value="<?php echo $_SESSION['reg_token']; ?>">

      <button type="submit">Зарегистрироваться</button>

  </form>

  <div class="switch-link">
      Уже есть аккаунт? <a href="index.php">Войти</a>
  </div>

</div>

</body>
</html>
