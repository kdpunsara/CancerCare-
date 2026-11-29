<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Create a patient account</title>
    <link rel="stylesheet" href="../../../public/css/base.css">
    <link rel="stylesheet" href="../../../public/css/auth.css">
    <style>
        .auth-body {
            background: linear-gradient(135deg, var(--navy) 0%, var(--navy-soft) 55%, #1c2b52 100%);
            padding: 40px 20px;
        }

        .register-wrap {
            max-width: 820px;
            gap: 22px;
        }

        .register-brand {
            align-self: flex-start;
        }

        .register-brand .brand-mark {
            display: flex;
            align-items: center;
            justify-content: center;
            color: #fff;
            font-weight: 800;
        }

        .register-card {
            width: 100%;
            max-width: 820px;
            padding: 38px 42px 32px;
        }

        .register-header {
            margin-bottom: 26px;
        }

        .register-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px 20px;
        }

        .register-card .app-form .register-grid .form-field {
            margin: 0;
        }

        .register-header .auth-subtitle {
            margin-bottom: 0;
        }

        .register-grid .form-field-wide {
            grid-column: 1 / -1;
        }

        .register-grid input,
        .register-grid select {
            width: 100%;
        }

        .register-error {
            display: flex;
            gap: 10px;
            margin-bottom: 20px;
            padding: 12px 14px;
            border: 1px solid #fac5cd;
            border-radius: var(--radius-sm);
            background: #fef3f5;
            color: #c53040;
            font-size: 13px;
            line-height: 1.45;
        }

        .register-error p {
            margin: 0;
        }

        .register-submit {
            width: 100%;
            margin-top: 22px;
            padding: 13px;
            font-size: 14px;
        }

        .register-footer {
            margin-top: 22px;
            padding-top: 20px;
            border-top: 1px solid var(--border);
            text-align: center;
            color: var(--text-muted);
            font-size: 13px;
        }

        .register-footer a {
            color: var(--blue);
            font-weight: 600;
        }

        .register-footer a:hover {
            color: var(--blue-dark);
            text-decoration: underline;
        }

        @media (max-width: 640px) {
            .auth-body { padding: 24px 12px; }
            .register-card { padding: 28px 22px 24px; }
            .register-grid { grid-template-columns: 1fr; }
            .register-grid .form-field-wide { grid-column: auto; }
        }
    </style>
</head>
<body class="auth-body">
<div class="auth-wrap auth-wrap-wide register-wrap">
    <div class="auth-brand register-brand">
        <div class="brand-mark" aria-hidden="true">AC</div>
        <div class="brand-text-dark">
            <h1>Apeksha OncoCare</h1>
            <p>Patient Portal</p>
        </div>
    </div>

    <main class="auth-card auth-card-wide register-card">
        <header class="register-header">
            <div class="welcome-tag">Patient Registration</div>
            <h2 class="auth-title">Create your account</h2>
            <p class="auth-subtitle">Register your contact and personal details to access your care online. Medical information and doctor assignment can be completed by your care team.</p>
        </header>

    <?php
    $error = isset($_GET['error']) ? $_GET['error'] : '';
    $errorMessages = [
        'invalid_registration' => 'Check your details. Passwords must match and be at least 8 characters long.',
        'duplicate' => 'That email address or NIC is already registered. Try signing in or contact the care team.',
        'registration_failed' => 'We could not create your account. Please try again or contact the care team.'
    ];
    if (isset($errorMessages[$error])):
    ?>
        <div class="register-error" role="alert">
            <span aria-hidden="true">!</span>
            <p><?= htmlspecialchars($errorMessages[$error], ENT_QUOTES, 'UTF-8') ?></p>
        </div>
    <?php endif; ?>

    <form class="app-form" action="../patient_actions.php" method="post">
        <input type="hidden" name="action" value="register_patient">

        <div class="register-grid">
            <div class="form-field">
                <label for="first_name">First name</label>
                <input type="text" id="first_name" name="first_name" maxlength="100" autocomplete="given-name" required>
            </div>
            <div class="form-field">
                <label for="last_name">Last name</label>
                <input type="text" id="last_name" name="last_name" maxlength="100" autocomplete="family-name" required>
            </div>
            <div class="form-field">
                <label for="nic">NIC number</label>
                <input type="text" id="nic" name="nic" maxlength="20" autocomplete="off" required>
            </div>
            <div class="form-field">
                <label for="dob">Date of birth</label>
                <input type="date" id="dob" name="dob" max="<?= date('Y-m-d') ?>" autocomplete="bday" required>
            </div>
            <div class="form-field">
                <label for="gender">Gender</label>
                <select id="gender" name="gender" required>
                    <option value="">Select gender</option>
                    <option value="female">Female</option>
                    <option value="male">Male</option>
                    <option value="other">Other</option>
                </select>
            </div>
            <div class="form-field">
                <label for="phone">Phone number</label>
                <input type="tel" id="phone" name="phone" maxlength="20" autocomplete="tel" required>
            </div>
            <div class="form-field form-field-wide">
                <label for="email">Email address</label>
                <input type="email" id="email" name="email" maxlength="100" autocomplete="email" required>
            </div>
            <div class="form-field">
                <label for="address">Address</label>
                <input type="text" id="address" name="address" autocomplete="street-address">
            </div>
            <div class="form-field">
                <label for="city">City</label>
                <input type="text" id="city" name="city" maxlength="100" autocomplete="address-level2">
            </div>
            <div class="form-field">
                <label for="blood_group">Blood group (optional)</label>
                <select id="blood_group" name="blood_group">
                    <option value="">Select blood group</option>
                    <option value="O+">O+</option>
                    <option value="O-">O-</option>
                    <option value="A+">A+</option>
                    <option value="A-">A-</option>
                    <option value="B+">B+</option>
                    <option value="B-">B-</option>
                    <option value="AB+">AB+</option>
                    <option value="AB-">AB-</option>
                </select>
            </div>
            <div class="form-field">
                <label for="emergency_contact">Emergency contact (optional)</label>
                <input type="tel" id="emergency_contact" name="emergency_contact" maxlength="20" autocomplete="tel">
            </div>
            <div class="form-field">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" minlength="8" autocomplete="new-password" required>
            </div>
            <div class="form-field">
                <label for="confirm_password">Confirm password</label>
                <input type="password" id="confirm_password" name="confirm_password" minlength="8" autocomplete="new-password" required>
            </div>
        </div>

        <button class="btn-primary btn-full register-submit" type="submit">Create account</button>
    </form>

        <p class="register-footer">Already registered? <a href="../../../login.php">Sign in</a></p>
    </main>
</div>
</body>
</html>
