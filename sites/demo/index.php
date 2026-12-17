<?php
/** @var string $metrikaId */
$year = date('Y');
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Python с нуля до Junior — онлайн-курс</title>
    <meta name="description" content="Онлайн-курс Python: 12 недель практики, менторство, помощь с трудоустройством.">
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><rect width='100' height='100' rx='24' fill='%234f46e5'/><text x='50' y='68' font-size='56' text-anchor='middle' fill='white' font-family='system-ui'>P</text></svg>">
    <link rel="stylesheet" href="/style.css">
    <?php if (!empty($metrikaId)): ?>
    <script>
        (function(m,e,t,r,i,k,a){m[i]=m[i]||function(){(m[i].a=m[i].a||[]).push(arguments)};
        m[i].l=1*new Date();k=e.createElement(t),a=e.getElementsByTagName(t)[0],k.async=1,k.src=r,a.parentNode.insertBefore(k,a)})
        (window, document, "script", "https://mc.yandex.ru/metrika/tag.js", "ym");
        ym(<?= (int)$metrikaId ?>, "init", { clickmap:true, trackLinks:true, accurateTrackBounce:true });
    </script>
    <?php endif; ?>
</head>
<body>

<header class="topbar">
    <div class="container topbar-inner">
        <a class="brand" href="/">
            <span class="brand-mark">P</span>
            <span class="brand-name">PyCourse</span>
        </a>
        <nav class="topnav">
            <a href="#program">Программа</a>
            <a href="#reviews">Отзывы</a>
            <a href="#faq">Вопросы</a>
        </nav>
        <a class="btn btn-primary" href="#apply">Оставить заявку</a>
    </div>
</header>

<section class="hero">
    <div class="container hero-inner">
        <div class="hero-copy">
            <span class="badge">Новый поток — 15 января</span>
            <h1>Python с нуля до <span class="grad">Junior</span></h1>
            <p class="lead">
                12 недель практики, живые менторы и реальные проекты в портфолио.
                Помогаем с резюме и первым собеседованием.
            </p>
            <div class="hero-cta">
                <a class="btn btn-primary btn-lg" href="#apply">Хочу на курс</a>
                <a class="btn btn-ghost btn-lg" href="#program">Программа</a>
            </div>
            <div class="hero-stats">
                <div><b>1 240+</b><span>выпускников</span></div>
                <div><b>12 недель</b><span>интенсив</span></div>
                <div><b>4.9 / 5</b><span>средняя оценка</span></div>
            </div>
        </div>
        <div class="hero-card" aria-hidden="true">
            <div class="code">
                <div class="code-dots"><i></i><i></i><i></i></div>
<pre><code><span class="c-key">def</span> <span class="c-fn">hello</span>(name):
    <span class="c-key">return</span> <span class="c-str">f"Привет, {name}!"</span>

<span class="c-fn">print</span>(hello(<span class="c-str">"мир"</span>))
<span class="c-cmt"># → Привет, мир!</span></code></pre>
            </div>
        </div>
    </div>
    <div class="hero-wave" aria-hidden="true"></div>
</section>

<section class="features container" id="features">
    <h2 class="section-title">Почему именно этот курс</h2>
    <div class="grid grid-4">
        <article class="card">
            <div class="icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M13 2 3 14h7l-1 8 10-12h-7l1-8Z"/></svg>
            </div>
            <h3>Старт за один вечер</h3>
            <p>Первую программу напишете на первом занятии. Без «теории ради теории».</p>
        </article>
        <article class="card">
            <div class="icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg>
            </div>
            <h3>Живые менторы</h3>
            <p>Разбор кода и созвоны каждую неделю. Не оставим один на один с ошибками.</p>
        </article>
        <article class="card">
            <div class="icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/></svg>
            </div>
            <h3>Портфолио из 4 проектов</h3>
            <p>Телеграм-бот, парсер, API-сервис и pet-проект — всё, что нужно для резюме.</p>
        </article>
        <article class="card">
            <div class="icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2Z"/></svg>
            </div>
            <h3>Поддержка 24/7</h3>
            <p>Чат с кураторами в Telegram. Отвечаем в среднем за 15 минут.</p>
        </article>
    </div>
</section>

<section class="program container" id="program">
    <h2 class="section-title">Программа курса</h2>
    <p class="section-sub">Каждый модуль заканчивается практикой и ревью кода.</p>
    <ol class="program-list">
        <li>
            <span class="num">01</span>
            <div>
                <h3>Основы Python и типы данных</h3>
                <p>Переменные, коллекции, функции, модули. Разбираем, как думает интерпретатор.</p>
            </div>
        </li>
        <li>
            <span class="num">02</span>
            <div>
                <h3>ООП и SOLID</h3>
                <p>Классы, наследование, композиция, dunder-методы. Пишем свой мини-фреймворк.</p>
            </div>
        </li>
        <li>
            <span class="num">03</span>
            <div>
                <h3>Базы данных и SQL</h3>
                <p>PostgreSQL, проектирование схем, SQLAlchemy ORM, миграции Alembic.</p>
            </div>
        </li>
        <li>
            <span class="num">04</span>
            <div>
                <h3>Веб и API</h3>
                <p>FastAPI, асинхронность, авторизация, тесты pytest и деплой в Docker.</p>
            </div>
        </li>
        <li>
            <span class="num">05</span>
            <div>
                <h3>Карьера</h3>
                <p>Резюме, LinkedIn, тестовые задания, mock-собеседования с HR.</p>
            </div>
        </li>
    </ol>
</section>

<section class="reviews" id="reviews">
    <div class="container">
        <h2 class="section-title">Отзывы выпускников</h2>
        <div class="grid grid-3">
            <figure class="card testimonial">
                <div class="avatar" style="background:#6366f1">АК</div>
                <blockquote>«За 3 месяца сменила профессию: из бухгалтера в junior-разработчика. Менторы реально разжёвывают код».</blockquote>
                <figcaption><b>Анна К.</b><span>Python-разработчик, DataLab</span></figcaption>
            </figure>
            <figure class="card testimonial">
                <div class="avatar" style="background:#0ea5e9">ДМ</div>
                <blockquote>«Курс построен на проектах. К собеседованию у меня было 4 работы в портфолио и отличное понимание основы».</blockquote>
                <figcaption><b>Дмитрий М.</b><span>Backend-разработчик, Ozon</span></figcaption>
            </figure>
            <figure class="card testimonial">
                <div class="avatar" style="background:#10b981">ЕС</div>
                <blockquote>«Очень комфортный темп и поддержка. Ни разу не осталась с проблемой один на один».</blockquote>
                <figcaption><b>Елена С.</b><span>Junior Python Developer</span></figcaption>
            </figure>
        </div>
    </div>
</section>

<section class="faq container" id="faq">
    <h2 class="section-title">Частые вопросы</h2>
    <details>
        <summary>Совсем без опыта в программировании — возьмут?</summary>
        <p>Да. Курс рассчитан на старт с нуля. Нужен только ноутбук и 10–12 часов в неделю.</p>
    </details>
    <details>
        <summary>Что если пропущу занятие?</summary>
        <p>Все занятия записываются. Запись, конспект и домашка открыты до конца курса.</p>
    </details>
    <details>
        <summary>Помогаете с трудоустройством?</summary>
        <p>Да: разбор резюме, репетиции собеседований, база вакансий партнёров и чат с вакансиями.</p>
    </details>
    <details>
        <summary>Можно оплатить в рассрочку?</summary>
        <p>Да, есть оплата частями от 6 месяцев. Условия пришлём после заявки.</p>
    </details>
</section>

<section class="cta" id="apply">
    <div class="container cta-inner">
        <div class="cta-copy">
            <h2>Оставить заявку</h2>
            <p>Перезвоним в течение 15 минут, расскажем про поток, ответим на вопросы.</p>
        </div>
        <div class="cta-form-wrap">
            <form id="leadForm" class="lead-form" novalidate>
                <!-- Honeypot -->
                <input type="text" name="website" class="hp" tabindex="-1" autocomplete="off" aria-hidden="true">

                <label class="field">
                    <span>Как вас зовут</span>
                    <input type="text" name="name" required autocomplete="name" placeholder="Иван">
                </label>

                <label class="field">
                    <span>Телефон или Telegram</span>
                    <input type="text" name="contact" required autocomplete="tel" placeholder="+7 999 000-00-00">
                </label>

                <label class="field">
                    <span>Тариф</span>
                    <select name="tariff">
                        <option value="Стандарт">Стандарт</option>
                        <option value="Про">Про — с ментором 1-на-1</option>
                        <option value="VIP">VIP — с гарантией трудоустройства</option>
                    </select>
                </label>

                <label class="field">
                    <span>Комментарий <small>(необязательно)</small></span>
                    <textarea name="message" rows="2" placeholder="Удобное время для звонка"></textarea>
                </label>

                <label class="checkbox">
                    <input type="checkbox" name="consent" value="1" required>
                    <span>Согласен на обработку персональных данных</span>
                </label>

                <button type="submit" class="btn btn-primary btn-lg btn-block" id="submitBtn">
                    Отправить заявку
                </button>

                <div id="formMsg" class="form-msg" role="status" aria-live="polite"></div>
            </form>
        </div>
    </div>
</section>

<footer class="footer">
    <div class="container footer-inner">
        <span>© <?= $year ?> PyCourse</span>
        <span>Демо-лендинг Airstrips</span>
    </div>
</footer>

<script>
(function () {
    var form = document.getElementById('leadForm');
    if (!form) return;

    var submitBtn = document.getElementById('submitBtn');
    var msgBox    = document.getElementById('formMsg');

    // ---- UTM из URL -> скрытые поля
    var utmKeys = ['utm_source','utm_medium','utm_campaign','utm_content','utm_term','yclid'];
    var params  = new URLSearchParams(window.location.search);
    utmKeys.forEach(function (key) {
        if (params.has(key)) {
            var input = document.createElement('input');
            input.type  = 'hidden';
            input.name  = key;
            input.value = params.get(key);
            form.appendChild(input);
        }
    });

    // ---- _ym_uid из cookie
    var ymMatch = document.cookie.match(/(?:^|;\s*)_ym_uid=([^;]+)/);
    if (ymMatch) {
        var ymInput = document.createElement('input');
        ymInput.type  = 'hidden';
        ymInput.name  = 'ym_client_id';
        ymInput.value = decodeURIComponent(ymMatch[1]);
        form.appendChild(ymInput);
    }

    // ---- Отправка
    form.addEventListener('submit', async function (e) {
        e.preventDefault();

        // Простая клиентская валидация
        if (!form.name.value.trim() || !form.contact.value.trim()) {
            showError('Заполните имя и контакт');
            return;
        }
        if (!form.consent.checked) {
            showError('Нужно согласие на обработку данных');
            return;
        }

        submitBtn.disabled = true;
        var originalText = submitBtn.textContent;
        submitBtn.textContent = 'Отправляем…';
        msgBox.className = 'form-msg';
        msgBox.textContent = '';

        try {
            var res  = await fetch('/submit', { method: 'POST', body: new FormData(form) });
            var data = await res.json();

            if (data.ok) {
                msgBox.className = 'form-msg form-msg-ok';
                msgBox.textContent = 'Спасибо! Заявка отправлена — мы скоро свяжемся.';
                form.reset();
            } else {
                showError(data.error || 'Не удалось отправить заявку');
            }
        } catch (err) {
            showError('Ошибка сети. Попробуйте ещё раз.');
        } finally {
            submitBtn.disabled = false;
            submitBtn.textContent = originalText;
        }
    });

    function showError(text) {
        msgBox.className = 'form-msg form-msg-err';
        msgBox.textContent = text;
    }
})();
</script>

</body>
</html>