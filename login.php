<?php
require_once __DIR__ . '/config.php';
if (!empty($_SESSION['uid'])) { header('Location:index.php'); exit; }
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $s = $pdo->prepare(
        'SELECT u.*, b.branch_name, b.branch_code
         FROM users u LEFT JOIN branches b ON b.id = u.branch_id
         WHERE u.username = ? AND u.active = 1 LIMIT 1'
    );
    $s->execute([trim($_POST['username'] ?? '')]);
    $u = $s->fetch();
    if ($u && password_verify($_POST['password'] ?? '', $u['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id'];
        $_SESSION['role'] = strtolower(trim((string)($u['role'] ?? 'staff')));
        $_SESSION['position'] = trim((string)($u['position'] ?? ''));
        $_SESSION['full_name'] = $u['full_name'] ?? $u['username'];
        $_SESSION['branch_id'] = isset($u['branch_id']) ? (int)$u['branch_id'] : null;
        $_SESSION['branch_name'] = $u['branch_name'] ?? 'Head Office';
        $_SESSION['branch_code'] = $u['branch_code'] ?? 'HO';
        audit_log('Authentication', 'LOGIN_SUCCESS', 'User', (int)$u['id'], null, ['username' => (string)$u['username']], 'User logged in successfully.');
        header('Location:index.php'); exit;
    }
    $err = 'Invalid username or password.';
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>AVG STOCK PLUS | Secure Login</title>
<link rel="stylesheet" href="assets/style.css">
<link rel="icon" type="image/png" href="logo.png">
  <link rel="apple-touch-icon" href="logo.png">
<style>
/* Premium cinematic logo intro */
.ag-intro{position:fixed;inset:0;z-index:99999;display:flex;flex-direction:column;align-items:center;justify-content:center;overflow:hidden;background:radial-gradient(circle at 50% 55%,#103b79 0,#061a3d 32%,#020817 72%,#01030a 100%);transition:opacity .8s ease,visibility .8s ease}
.ag-intro.hide{opacity:0;visibility:hidden;pointer-events:none}
.ag-intro:before{content:"";position:absolute;width:100vmax;height:100vmax;border-radius:50%;background:radial-gradient(circle,rgba(24,119,255,.16),transparent 55%);animation:agPulse 2.8s ease-in-out infinite}
.ag-intro-stars,.ag-intro-stars:before,.ag-intro-stars:after{position:absolute;inset:0;content:"";background-image:radial-gradient(circle,rgba(255,255,255,.9) 0 1px,transparent 1.5px);background-size:90px 90px;opacity:.3;animation:agStars 8s linear infinite}
.ag-intro-stars:before{background-size:137px 137px;opacity:.2;animation-duration:12s}.ag-intro-stars:after{background-size:211px 211px;opacity:.16;animation-duration:16s}
.ag-energy{position:absolute;width:min(72vw,620px);height:min(72vw,620px);border-radius:50%;border:4px solid transparent;border-top-color:#18a9ff;border-right-color:#ffad1f;filter:drop-shadow(0 0 12px #168fff) drop-shadow(0 0 25px #ff9d00);animation:agSpin 2.2s cubic-bezier(.55,.05,.25,.95) forwards}
.ag-energy-a{transform:rotate(-22deg)}.ag-energy-b{width:min(60vw,510px);height:min(60vw,510px);border-width:2px;border-top-color:#48d5ff;border-left-color:#ff7b00;opacity:.8;animation:agSpinReverse 2.5s cubic-bezier(.55,.05,.25,.95) forwards}
.ag-platform{position:absolute;bottom:15%;width:min(62vw,520px);height:28px;border-radius:50%;background:radial-gradient(ellipse,rgba(255,174,35,.95),rgba(26,134,255,.75) 35%,transparent 70%);box-shadow:0 0 25px #ffad20,0 0 60px #137eff;animation:agPlatform 1.4s ease-out forwards}
.ag-platform:before{content:"";position:absolute;left:5%;right:5%;top:-8px;height:18px;border:2px solid #ffb329;border-radius:50%;box-shadow:0 0 15px #ff9d00,inset 0 0 12px #168dff}.ag-platform span{display:block;width:18px;height:18px;margin:-3px auto 0;border-radius:50%;background:white;box-shadow:0 0 18px #fff,0 0 45px #25a9ff}
.ag-intro-logo{position:absolute;width:min(280px,52vw);aspect-ratio:1;display:flex;align-items:center;justify-content:center;animation:agLogo .95s 1.15s cubic-bezier(.2,.8,.2,1) both}
.ag-intro-logo img{width:100%;height:100%;object-fit:contain;filter:drop-shadow(0 0 12px rgba(34,162,255,.9)) drop-shadow(0 0 28px rgba(255,160,20,.65));animation:agFloat 2s 2s ease-in-out infinite}
.ag-intro-logo:after{content:"";position:absolute;inset:8%;border-radius:50%;border:1px solid rgba(255,188,70,.5);box-shadow:0 0 30px rgba(29,146,255,.35);animation:agHalo 1.2s 1.3s ease-out both}
.ag-laurel{display:none}
.ag-intro-title{position:absolute;top:68%;font:900 clamp(28px,5vw,58px)/1 Arial,sans-serif;letter-spacing:.09em;color:#fff;text-shadow:0 0 10px #b8d8ff,0 0 24px #168fff;opacity:0;transform:translateY(25px) scale(.9);animation:agText .8s 2.15s ease-out forwards}
.ag-intro-subtitle{position:absolute;top:77%;font:800 clamp(15px,2.6vw,28px)/1 Arial,sans-serif;letter-spacing:.28em;color:#ffbd32;text-shadow:0 0 12px rgba(255,161,0,.75);opacity:0;animation:agSub .7s 2.55s ease-out forwards}.ag-intro-subtitle i{display:inline-block;width:55px;height:2px;vertical-align:middle;background:#ffbd32;box-shadow:0 0 8px #ff9f00;margin:0 10px}
@keyframes agSpin{0%{transform:scale(.2) rotate(-180deg);opacity:0}25%{opacity:1}100%{transform:scale(1) rotate(120deg);opacity:1}}
@keyframes agSpinReverse{0%{transform:scale(.1) rotate(180deg);opacity:0}35%{opacity:.9}100%{transform:scale(1) rotate(-130deg);opacity:.75}}
@keyframes agLogo{0%{transform:translateY(100px) scale(.15);opacity:0;filter:blur(8px)}70%{transform:translateY(-8px) scale(1.08);opacity:1;filter:blur(0)}100%{transform:translateY(0) scale(1);opacity:1}}
@keyframes agText{to{opacity:1;transform:translateY(0) scale(1)}}@keyframes agSub{from{opacity:0;transform:translateY(12px)}to{opacity:1;transform:translateY(0)}}
@keyframes agPlatform{from{opacity:0;transform:scaleX(.1)}to{opacity:1;transform:scaleX(1)}}@keyframes agPulse{0%,100%{transform:scale(.9);opacity:.5}50%{transform:scale(1.08);opacity:1}}@keyframes agStars{from{transform:translateY(0)}to{transform:translateY(-80px)}}@keyframes agFloat{0%,100%{transform:translateY(0)}50%{transform:translateY(-8px)}}@keyframes agHalo{from{transform:scale(.3);opacity:0}to{transform:scale(1);opacity:1}}
@media(max-width:600px){.ag-energy{width:100vw;height:100vw}.ag-energy-b{width:82vw;height:82vw}.ag-platform{bottom:16%;width:78vw}.ag-intro-logo{width:52vw}.ag-intro-title{top:67%}.ag-intro-subtitle{top:75%}.ag-intro-subtitle i{width:28px;margin:0 6px}}
@media(prefers-reduced-motion:reduce){.ag-intro *{animation:none!important}.ag-intro-title,.ag-intro-subtitle{opacity:1;transform:none}.ag-intro-logo{opacity:1}}

.login-page-title{
  position:relative;
  z-index:20;
  display:flex;
  align-items:center;
  justify-content:center;
  gap:12px;
  width:fit-content;
  margin:0 auto 14px;
  padding:8px 18px;
  border:1px solid rgba(255,255,255,.18);
  border-radius:18px;
  background:rgba(5,24,62,.48);
  backdrop-filter:blur(12px);
  -webkit-backdrop-filter:blur(12px);
  box-shadow:0 10px 30px rgba(0,0,0,.18);
}
.login-page-title img{
  width:42px;
  height:42px;
  object-fit:contain;
  filter:drop-shadow(0 2px 7px rgba(32,151,255,.55));
}
.login-page-title div{
  display:flex;
  flex-direction:column;
  align-items:flex-start;
  line-height:1.05;
}
.login-page-title strong{
  color:#fff;
  font:900 17px/1 Arial,sans-serif;
  letter-spacing:.08em;
}
.login-page-title span{
  margin-top:5px;
  color:rgba(255,255,255,.72);
  font:700 8px/1 Arial,sans-serif;
  letter-spacing:.16em;
}
@media(max-width:600px){
  .login-page-title{margin:8px auto 10px;padding:7px 13px;gap:9px}
  .login-page-title img{width:34px;height:34px}
  .login-page-title strong{font-size:13px}
  .login-page-title span{font-size:6.5px;letter-spacing:.12em}
}

</style>
</head>
<body class="ag-login-page">
<!-- Premium AGILAVETRI animated logo intro -->
<div id="agIntro" class="ag-intro" aria-hidden="true">
  <div class="ag-intro-stars"></div>
  <div class="ag-energy ag-energy-a"></div>
  <div class="ag-energy ag-energy-b"></div>
  <div class="ag-platform"><span></span></div>
  <div class="ag-intro-logo">
    <img src="assets/agilavetri-logo.png" alt="AGILAVETRI GROUPS">
    <div class="ag-laurel ag-laurel-left"></div><div class="ag-laurel ag-laurel-right"></div>
  </div>
  <div class="ag-intro-title">AGILAVETRI</div>
  <div class="ag-intro-subtitle"><i></i> GROUPS <i></i></div>
</div>
<div class="login-scene">
  <div class="login-glow login-glow-one"></div><div class="login-glow login-glow-two"></div>
  <div class="login-page-title">
    <img src="logo.png" alt="AGILAVETRI GROUPS">
    <div><strong>AVG STOCK PLUS</strong><span>BRANCH BILLING &amp; COLLECTION SYSTEM</span></div>
  </div>
<header class="login-topbar">
    <a class="login-brand" href="login.php"><img src="assets/agilavetri-logo.png" alt="AVG STOCK PLUS logo"><span><b>AVG STOCK PLUS</b><small>BRANCH BILLING &amp; COLLECTION SYSTEM</small></span></a>
    <div class="login-top-tag"><span class="login-live-dot"></span> SECURE BUSINESS PORTAL</div>
  </header>
  <div class="login-slogan" aria-hidden="true">Together for<br>Better Tomorrow...</div>
  <main class="login-layout">
    <section class="login-intro">
      <div class="login-eyebrow"><span></span> PEOPLE&nbsp; | &nbsp;GROWTH&nbsp; | &nbsp;TRUST</div>
      <h1>Every collection.<br><span>Every branch.</span><br>One trusted system.</h1>
      <p>Manage billing, customer payments and branch collections with clarity, confidence and control.</p>
      <div class="login-stat-row">
        <div class="login-stat"><strong>01</strong><span>Unified billing</span></div>
        <div class="login-stat"><strong>02</strong><span>Branch control</span></div>
        <div class="login-stat"><strong>03</strong><span>Clear reporting</span></div>
      </div>
      <div class="login-orbit orbit-one"></div><div class="login-orbit orbit-two"></div>
      <div class="login-bottom-note"><span class="login-shield">✓</span><span><b>Built for your team</b><small>Authorized access for AVG STOCK PLUS users</small></span></div>
    </section>
    <section class="login-form-wrap">
      <div class="login-card">
        <div class="login-card-brand"><img src="assets/agilavetri-logo.png" alt="AVG STOCK PLUS logo"></div>
        <div class="login-card-heading"><span class="login-welcome">WELCOME BACK</span><h2>Sign in to continue</h2><p>Enter your account details to access the billing portal.</p></div>
        <?php if ($err): ?><div class="login-error" role="alert"><span>!</span><?=e($err)?></div><?php endif; ?>
        <form method="post" class="login-form" autocomplete="off">
          <input type="hidden" name="csrf" value="<?=e(csrf())?>">
          <label for="username">Username</label>
          <div class="login-input-wrap"><span class="login-input-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"></circle><path d="M4 21c0-4.2 3.4-7 8-7s8 2.8 8 7"></path></svg></span><input id="username" name="username" placeholder="Enter your username" required autocomplete="off" autofocus></div>
          <label for="password">Password</label>
          <div class="login-input-wrap"><span class="login-input-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="4" y="10" width="16" height="11" rx="2"></rect><path d="M8 10V7a4 4 0 0 1 8 0v3"></path></svg></span><input id="password" name="password" type="password" placeholder="Enter your password" required autocomplete="new-password" readonly onfocus="this.removeAttribute('readonly')"><button class="login-eye" type="button" aria-label="Show password" onclick="togglePassword()"><svg viewBox="0 0 24 24"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg></button></div>
          <button type="submit" class="login-submit"><span>Sign In Securely</span><svg viewBox="0 0 24 24"><path d="M5 12h14M13 6l6 6-6 6"></path></svg></button>
        </form>
        <div class="login-security"><span class="login-lock">✓</span><span><b>Secure access</b><small>Only authorized users can sign in</small></span></div>
        <div class="login-card-footer">Need access? Contact your system administrator.</div>
      </div>
      <div class="login-form-caption">AVG STOCK PLUS <span>•</span> BILLING &amp; COLLECTION</div>
    </section>
    <aside class="login-features" aria-label="System features">
      <div class="login-features-heading"><span>YOUR WORKSPACE</span><h2>Everything in<br>one place.</h2></div>
      <div class="login-feature"><span class="feature-icon feature-blue"><svg viewBox="0 0 24 24"><rect x="4" y="3" width="16" height="18" rx="2"></rect><path d="M8 8h8M8 12h5M8 16h8"></path></svg></span><span><b>Billing Management</b><small>Fast and accurate receipts</small></span></div>
      <div class="login-feature"><span class="feature-icon feature-green"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"></circle><circle cx="17" cy="9" r="2.5"></circle><path d="M3 20c0-4 2-6 6-6s6 2 6 6M15 15c3.5-.5 6 1.5 6 5"></path></svg></span><span><b>Collection Tracking</b><small>Customer and payment records</small></span></div>
      <div class="login-feature"><span class="feature-icon feature-orange"><svg viewBox="0 0 24 24"><path d="M4 20V12M10 20V7M16 20V4M22 20H2"></path><path d="m3 8 6-4 5 3 7-5"></path></svg></span><span><b>Reports &amp; Analytics</b><small>Branch-wise collection reports</small></span></div>
      <div class="login-feature"><span class="feature-icon feature-purple"><svg viewBox="0 0 24 24"><circle cx="9" cy="7" r="3"></circle><path d="M3 19c0-4 2-6 6-6s6 2 6 6M17 4a3 3 0 0 1 0 6M17 13c2.5.2 4 2.1 4 5"></path></svg></span><span><b>Staff &amp; Branches</b><small>Organized team access</small></span></div>
      <div class="login-feature"><span class="feature-icon feature-pink"><svg viewBox="0 0 24 24"><path d="M6 3h9l4 4v14H6zM14 3v5h5M9 13h7M9 17h7"></path></svg></span><span><b>Schemes &amp; Receipts</b><small>Easy record retrieval</small></span></div>
      <div class="login-feature"><span class="feature-icon feature-cyan"><svg viewBox="0 0 24 24"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"></path><circle cx="12" cy="10" r="2.5"></circle></svg></span><span><b>Multi-Branch Support</b><small>One system, multiple branches</small></span></div>
    </aside>
  </main>
  <section class="login-benefits"><div><span class="benefit-mark benefit-shield">✓</span><span><b>Secure System</b><small>Your data matters</small></span></div><div><span class="benefit-mark benefit-speed">↯</span><span><b>Fast &amp; Reliable</b><small>Made for daily work</small></span></div><div><span class="benefit-mark benefit-easy">✦</span><span><b>Easy to Use</b><small>Clear and simple layout</small></span></div><div><span class="benefit-mark benefit-complete">▥</span><span><b>Complete Solution</b><small>Billing &amp; collection</small></span></div></section>
  <footer class="login-footer">© <?=date('Y')?> AVG STOCK PLUS. All rights reserved. <span>•</span> Branch Billing &amp; Collection System</footer>
</div>
<script>
(function(){const intro=document.getElementById('agIntro'); if(!intro)return; const hide=()=>intro.classList.add('hide'); setTimeout(hide,4200); intro.addEventListener('click',hide);})();
function togglePassword(){const p=document.getElementById('password');const b=document.querySelector('.login-eye');const show=p.type==='password';p.type=show?'text':'password';b.setAttribute('aria-label',show?'Hide password':'Show password');}</script>
</body></html>
