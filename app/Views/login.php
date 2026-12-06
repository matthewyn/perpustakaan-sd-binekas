<?= $this->extend('layout', ['bodyClass' => 'login-page']) ?>
<?= $this->section('content') ?>

<style>
body.login-page {
    display: flex;
    flex-direction: column;
    min-height: 100vh;
    min-height: 100dvh;
}
body.login-page > .navbar {
    flex: 0 0 auto;
}
body.login-page > .container-xxl {
    display: flex;
    flex-direction: column;
    flex: 1 0 auto;
    min-width: 0;
}
body.login-page .login-container {
    display: flex;
    align-items: center;
    justify-content: center;
    flex: 1 0 auto;
    min-width: 0;
    min-height: 0;
    padding: 10px;
}
body.login-page .login-card {
    background: #ffffff;
    border-radius: 12px;
    box-shadow: 0 8px 24px rgba(0, 0, 0, 0.1);
    border: none;
    overflow: hidden;
    width: 100%;
    min-width: 0;
}
body.login-page .login-body {
    padding: 40px 30px;
    min-width: 0;
}
body.login-page .login-body h4 {
    font-weight: 600;
    color: #333;
}
body.login-page .login-column,
body.login-page .login-body .input-group,
body.login-page .login-body .form-control {
    min-width: 0;
}
body.login-page .login-body .input-group-text,
body.login-page #togglePassword {
    flex: 0 0 auto;
}
body.login-page .login-body .alert,
body.login-page .login-body .form-text,
body.login-page .login-body small {
    overflow-wrap: anywhere;
    white-space: normal;
}
body.login-page .navbar .container,
body.login-page .navbar .d-flex,
body.login-page .navbar-brand {
    min-width: 0;
}
body.login-page .navbar-brand {
    white-space: normal;
    overflow-wrap: anywhere;
}
body.login-page #navbarLogo {
    flex: 0 0 auto;
    object-fit: contain;
}

@media (max-width: 991.98px) {
    body.login-page .login-container {
        padding: 1rem 0;
    }
    body.login-page .login-container > .container,
    body.login-page .login-column {
        padding-inline: 0;
    }
    body.login-page .login-container > .container > .row {
        margin-inline: 0;
    }
    body.login-page .login-body {
        padding: 1.5rem clamp(1rem, 4vw, 1.875rem);
    }
    body.login-page #loginTitle {
        font-size: 1.5rem;
        line-height: 1.3;
    }
    body.login-page .login-body .text-mobile-sm,
    body.login-page .login-body .text-mobile-md {
        font-size: 1rem;
        line-height: 1.5;
    }
    body.login-page .login-body .text-mobile-xs {
        font-size: 0.875rem;
        line-height: 1.5;
    }
    body.login-page .login-body .form-control {
        font-size: 1rem;
        min-height: 2.75rem;
    }
    body.login-page #togglePassword {
        min-width: 2.75rem;
        min-height: 2.75rem;
    }
    body.login-page #loginForm button[type="submit"] {
        font-size: 1rem;
        min-height: 2.75rem;
        white-space: normal;
        overflow-wrap: anywhere;
    }
    body.login-page #loginForm .text-center > a {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-height: 2.75rem;
        max-width: 100%;
        white-space: normal;
    }
    body.login-page .login-body .alert-dismissible {
        padding-inline-end: 3.5rem;
    }
    body.login-page .login-body .alert-dismissible .btn-close {
        box-sizing: border-box;
        min-width: 2.75rem;
        min-height: 2.75rem;
        padding: 0.75rem;
    }
    body.login-page .navbar > .container {
        flex-wrap: nowrap;
        gap: 0.5rem;
    }
    body.login-page .navbar .container > .d-flex,
    body.login-page .navbar .container > .d-flex > .d-flex {
        flex: 1 1 auto;
    }
    body.login-page .navbar-brand.text-mobile-md {
        font-size: 1.25rem;
        line-height: 1.25;
        margin-right: 0;
    }
    body.login-page #navbarLogo {
        width: 48px;
        height: auto;
    }
    body.login-page #navbarProfileImg {
        width: 40px;
        height: 40px;
    }
    body.login-page #loginLink,
    body.login-page .navbar .btn,
    body.login-page .navbar .dropdown-item {
        font-size: 1rem;
    }
    body.login-page #loginLink {
        display: inline-flex;
        align-items: center;
        min-height: 2.75rem;
    }
    body.login-page #loginLink,
    body.login-page #navbarNavDropdown,
    body.login-page .navbar .btn {
        flex: 0 0 auto;
    }
}

@media (max-width: 575.98px) {
    body.login-page .navbar-brand.text-mobile-md {
        font-size: 1rem;
    }
    body.login-page #navbarLogo {
        width: 40px;
    }
    body.login-page .navbar .container > .gap-3 {
        gap: 0.5rem !important;
    }
}

@media (max-height: 600px) {
    body.login-page .login-container {
        align-items: flex-start;
        padding-block: 1rem;
    }
}
</style>

<div class="login-container">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-12 col-sm-10 col-md-8 col-lg-4 login-column">
                <div class="login-card">
                    <div class="login-body">
                        <h4 class="text-center mb-1 h-mobile-lg" id="loginTitle">Login</h4>
                        <p class="text-center text-muted mb-4 text-mobile-sm">Selamat datang kembali</p>
                        
                        <?php if (session()->getFlashdata('error')): ?>
                            <div class="alert alert-danger alert-custom alert-dismissible fade show" role="alert">
                                <i class="bi bi-exclamation-circle me-2"></i>
                                <?= session()->getFlashdata('error') ?>
                                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup pesan"></button>
                            </div>
                        <?php endif; ?>
                        
                        <?php if (session()->getFlashdata('success')): ?>
                            <div class="alert alert-success alert-custom alert-dismissible fade show" role="alert">
                                <i class="bi bi-check-circle me-2"></i>
                                <?= session()->getFlashdata('success') ?>
                                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup pesan"></button>
                            </div>
                        <?php endif; ?>
                        
                        <form method="post" action="<?= base_url('login') ?>" id="loginForm">
                            <?= csrf_field() ?>
                            
                            <div class="mb-3">
                                <label for="username" class="form-label required text-mobile-sm">Username</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light">
                                        <i class="bi bi-person"></i>
                                    </span>
                                    <input type="text" 
                                           class="form-control form-control-mobile" 
                                           id="username" 
                                           name="username" 
                                           placeholder="Masukkan username atau nama depan"
                                           autocomplete="username"
                                           required>
                                </div>
                                <small class="form-text text-muted text-mobile-xs">
                                    Gunakan nama depan Anda
                                </small>
                            </div>
                            
                            <div class="mb-4">
                                <label for="password" class="form-label required text-mobile-sm">Password</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light">
                                        <i class="bi bi-lock"></i>
                                    </span>
                                    <input type="password" 
                                           id="password" 
                                           name="password" 
                                           class="form-control form-control-mobile" 
                                           placeholder="Masukkan password"
                                           autocomplete="current-password"
                                           required>
                                    <button class="btn btn-outline-secondary" 
                                            type="button" 
                                            id="togglePassword" aria-label="Tampilkan atau sembunyikan password" aria-controls="password">
                                        <i class="bi bi-eye" id="eyeIcon"></i>
                                    </button>
                                </div>
                                <small class="form-text text-muted text-mobile-xs">
                                    Gunakan NISN/NIP, jika ini pertama kali login
                                </small>
                            </div>
                            
                            <button type="submit" class="btn btn-primary btn-mobile-sm w-100 mb-3">
                                <i class="bi bi-box-arrow-in-right me-2"></i>
                                Login
                            </button>
                            
                            <div class="text-center">
                                <a href="<?= base_url('forgot-password') ?>" class="text-decoration-none text-mobile-md">
                                    <i class="bi bi-question-circle me-1"></i>
                                    Lupa Password?
                                </a>
                            </div>
                        </form>
                        
                        <hr class="my-4">
                        
                        <div class="text-center">
                            <small class="text-muted text-mobile-xs">
                                Hak Cipta &copy; <?= date('Y') ?> Perpustakaan Binekas
                            </small>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const togglePassword = document.getElementById('togglePassword');
    const passwordInput = document.getElementById('password');
    const eyeIcon = document.getElementById('eyeIcon');
    
    if (togglePassword) {
        togglePassword.addEventListener('click', function() {
            const type = passwordInput.getAttribute('type') === 'password' ? 'text' : 'password';
            passwordInput.setAttribute('type', type);
            
            if (type === 'password') {
                eyeIcon.className = 'bi bi-eye';
            } else {
                eyeIcon.className = 'bi bi-eye-slash';
            }
        });
    }
    
    const loginForm = document.getElementById('loginForm');
    if (loginForm) {
        loginForm.addEventListener('submit', function(e) {
            const username = document.getElementById('username').value.trim();
            const password = document.getElementById('password').value;
            
            if (!username || !password) {
                e.preventDefault();
                alert('Username dan password harus diisi!');
                return false;
            }
            
            const submitBtn = loginForm.querySelector('button[type="submit"]');
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Loading...';
        });
    }
    
    const alerts = document.querySelectorAll('.alert-dismissible');
    alerts.forEach(function(alert) {
        setTimeout(function() {
            const bsAlert = new bootstrap.Alert(alert);
            bsAlert.close();
        }, 5000);
    });
    

    document.getElementById('username')?.focus();
});
</script>

<?= $this->endSection() ?>