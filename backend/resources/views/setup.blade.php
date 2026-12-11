<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>راه‌اندازی آرشیدا</title>
    <style>
        :root { color-scheme: light; font-family: Tahoma, Arial, sans-serif; }
        body { margin: 0; min-height: 100vh; background: #f4f8f8; color: #001514; display: grid; place-items: center; padding: 24px; box-sizing: border-box; }
        main { width: min(100%, 620px); background: #fff; border: 1px solid #dce8e8; border-radius: 18px; padding: 28px; box-sizing: border-box; box-shadow: 0 12px 36px #00151412; }
        h1 { margin: 0 0 8px; font-size: 25px; } p { color: #526564; line-height: 1.9; margin-top: 0; }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
        label { display: block; font-size: 13px; margin: 0 0 7px; font-weight: 700; }
        input, select { width: 100%; min-height: 44px; border: 1px solid #cbd9d8; border-radius: 9px; padding: 9px 11px; box-sizing: border-box; background: white; color: inherit; font: inherit; }
        .field { margin-bottom: 15px; } .full { grid-column: 1 / -1; }
        button { width: 100%; min-height: 48px; border: 0; border-radius: 10px; background: #05bbcc; color: #001514; font: inherit; font-weight: 700; cursor: pointer; }
        button:disabled { opacity: .6; cursor: wait; }
        #message { white-space: pre-line; margin-top: 14px; color: #a3261b; font-size: 13px; }
        .done { color: #087d69 !important; }
        @media (max-width: 560px) { main { padding: 20px; } .grid { grid-template-columns: 1fr; } .full { grid-column: auto; } }
    </style>
</head>
<body>
<main>
    <h1>راه‌اندازی آرشیدا</h1>
    @if ($installed)
        <p>این نصب قبلاً راه‌اندازی شده است. ساخت مالک دوم از این مسیر مجاز نیست.</p>
        <p class="done">راه‌اندازی کامل شده است.</p>
    @else
        <p>اطلاعات سایت و حساب مالک اصلی را وارد کنید. این فرایند فقط یک‌بار قابل اجراست.</p>
        <form id="setup-form">
            <div class="grid">
                <div class="field">
                    <label for="owner_name">نام مالک</label>
                    <input id="owner_name" name="owner_name" required minlength="2" maxlength="160" autocomplete="name">
                </div>
                <div class="field">
                    <label for="owner_username">نام کاربری (اختیاری)</label>
                    <input id="owner_username" name="owner_username" minlength="3" maxlength="64" autocomplete="username">
                </div>
                <div class="field full">
                    <label for="owner_email">ایمیل مالک</label>
                    <input id="owner_email" name="owner_email" type="email" required maxlength="255" autocomplete="email">
                </div>
                <div class="field">
                    <label for="password">رمز عبور</label>
                    <input id="password" name="password" type="password" required minlength="12" autocomplete="new-password">
                </div>
                <div class="field">
                    <label for="password_confirmation">تکرار رمز عبور</label>
                    <input id="password_confirmation" name="password_confirmation" type="password" required minlength="12" autocomplete="new-password">
                </div>
                <div class="field">
                    <label for="country_code">کشور</label>
                    <select id="country_code" name="country_code" required>
                        <option value="IR" selected>ایران</option>
                        <option value="IE">ایرلند</option>
                        <option value="GB">بریتانیا</option>
                        <option value="US">ایالات متحده</option>
                        <option value="DE">آلمان</option>
                        <option value="TR">ترکیه</option>
                        <option value="AE">امارات</option>
                    </select>
                </div>
                <div class="field">
                    <label for="site_type">نوع سایت</label>
                    <select id="site_type" name="site_type" required>
                        <option value="personal">شخصی</option>
                        <option value="corporate">شرکتی</option>
                        <option value="commerce">فروشگاهی</option>
                        <option value="service">خدماتی</option>
                        <option value="education">آموزشی</option>
                        <option value="news">خبری</option>
                    </select>
                </div>
                <div class="field">
                    <label for="site_name">نام سایت</label>
                    <input id="site_name" name="site_name" required minlength="2" maxlength="160">
                </div>
                <div class="field">
                    <label for="site_title">عنوان سایت</label>
                    <input id="site_title" name="site_title" maxlength="180">
                </div>
            </div>
            <button id="submit" type="submit">ایجاد سایت و حساب مالک</button>
            <div id="message" role="status" aria-live="polite"></div>
        </form>
        <script>
            const form = document.getElementById('setup-form');
            const button = document.getElementById('submit');
            const message = document.getElementById('message');
            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                button.disabled = true;
                message.className = '';
                message.textContent = 'در حال راه‌اندازی...';
                const payload = Object.fromEntries(new FormData(form).entries());
                try {
                    const response = await fetch('/setup', {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                        },
                        body: JSON.stringify(payload)
                    });
                    const result = await response.json();
                    if (!response.ok) {
                        const errors = result.errors ? Object.values(result.errors).flat().join('\n') : (result.message || 'راه‌اندازی انجام نشد.');
                        throw new Error(errors);
                    }
                    message.className = 'done';
                    message.textContent = 'راه‌اندازی انجام شد. در حال ورود به سایت...';
                    window.location.assign('/');
                } catch (error) {
                    message.textContent = error.message || 'ارتباط با سرور برقرار نشد.';
                    button.disabled = false;
                }
            });
        </script>
    @endif
</main>
</body>
</html>
