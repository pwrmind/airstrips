<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Демо-лендинг Airstrips</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="/style.css" rel="stylesheet">
    <?php if (!empty($metrikaId)): ?>
    <script>
        (function(m,e,t,r,i,k,a){m[i]=m[i]||function(){(m[i].a=m[i].a||[]).push(arguments)};
        m[i].l=1*new Date();k=e.createElement(t),a=e.getElementsByTagName(t)[0],k.async=1,k.src=r,a.parentNode.insertBefore(k,a)})
        (window, document, "script", "https://mc.yandex.ru/metrika/tag.js", "ym");
        ym(<?= (int)$metrikaId ?>, "init", { clickmap:true, trackLinks:true, accurateTrackBounce:true });
    </script>
    <?php endif; ?>
</head>
<body class="bg-light">
<div class="container py-5" style="max-width: 540px;">
    <div class="card p-4 shadow-sm landing-card">
        <h1 class="h3 mb-3">Оставьте заявку на консультацию</h1>

        <form id="leadForm">
            <input type="text" name="website" style="display:none" tabindex="-1" autocomplete="off">

            <div class="mb-3">
                <input type="text" name="name" class="form-control" placeholder="Ваше имя" required>
            </div>
            <div class="mb-3">
                <input type="text" name="contact" class="form-control" placeholder="Телефон или Telegram" required>
            </div>
            <div class="mb-3">
                <select name="tariff" class="form-select">
                    <option value="Базовый">Тариф: Базовый</option>
                    <option value="Премиум">Тариф: Премиум</option>
                </select>
            </div>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="consent" value="1" id="consent" required>
                <label class="form-check-label small" for="consent">
                    Согласен на обработку персональных данных
                </label>
            </div>

            <button type="submit" class="btn btn-primary w-100">Отправить</button>
        </form>

        <div id="msg" class="mt-3"></div>
    </div>
</div>

<script>
document.getElementById('leadForm').addEventListener('submit', async function(e) {
    e.preventDefault();
    const fd = new FormData(this);

    // _ym_uid из cookie, если есть
    const m = document.cookie.match(/_ym_uid=([^;]+)/);
    if (m) fd.append('ym_client_id', m[1]);

    const res = await fetch('/submit', { method: 'POST', body: fd });
    const data = await res.json();
    const msg = document.getElementById('msg');

    if (data.ok) {
        msg.innerHTML = '<div class="alert alert-success py-2">Заявка отправлена!</div>';
        this.reset();
    } else {
        msg.innerHTML = '<div class="alert alert-danger py-2">' + (data.error || 'Ошибка') + '</div>';
    }
});
</script>
</body>
</html>