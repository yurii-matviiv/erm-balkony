<?php
// app/Views/Alerts/telegram-connect.php
// Обов'язкове вікно «підключіть Telegram-бота». Підключається в кінці layout (поруч із reminder-for-manager.php).
// Закрити його не можна: воно зникає лише коли менеджер підключив бота.
// На самій сторінці нічого не рахується і в мережу не ходить: лише читається сесія.
// - Якщо в сесії вже є «не підключено», вікно показується одразу, на кожній сторінці.
// - Якщо перевірки ще не було або вона старша за годину (підключено: за добу), через 1 хвилину після завантаження
//   сторінки робиться один запит /telegram-connect/check (старіша відповідь у цей час лишається в силі).
// - Після натискання «Підключитись» вікно кілька хвилин саме перевіряє статус (раз на 5 секунд) і закривається, коли підключено.

$tgState = isset($_SESSION['tg_connect']) ? $_SESSION['tg_connect'] : null;
$tgEnabled = !empty($_SESSION['user_id']) && defined('ERM_TELEGRAM_KEY') && ERM_TELEGRAM_KEY !== '';
$tgShowNow = $tgEnabled && $tgState && !empty($tgState['show']) && !empty($tgState['url']);
$tgNeedCheck = $tgEnabled && (!$tgState || $tgState['expires'] <= time());

if ($tgShowNow || $tgNeedCheck): ?>
<script>
(function () {
    var initialUrl = <?php echo $tgShowNow ? json_encode($tgState['url']) : 'null'; ?>;
    var needCheck = <?php echo $tgNeedCheck ? 'true' : 'false'; ?>;
    var modalOpen = false;

    function ask(force, done) {
        var xhr = new XMLHttpRequest();
        xhr.open('GET', '/telegram-connect/check' + (force ? '?force=1' : ''), true);
        xhr.timeout = 8000;
        xhr.onload = function () {
            var res;
            try { res = JSON.parse(xhr.responseText); } catch (e) { return; }
            done(res);
        };
        xhr.send();
    }

    function showModal(url) {
        if (modalOpen || !window.jQuery || !jQuery.fn.modal) { return; }
        modalOpen = true;

        var wrap = document.createElement('div');
        wrap.innerHTML =
            '<div class="modal fade" id="tgConnectModal" tabindex="-1" role="dialog" data-backdrop="static" data-keyboard="false">' +
            '<div class="modal-dialog modal-dialog-centered" role="document"><div class="modal-content">' +
            '<div class="modal-header"><h5 class="modal-title">Повідомлення від адміністратора</h5></div>' +
            '<div class="modal-body">Для подальшої роботи вам необхідно підключитись до Telegram-бота «Помічник БТВ». ' +
            'Через нього ви отримуватимете нагадування та сповіщення. Після підключення це вікно закриється саме.</div>' +
            '<div class="modal-footer"><a class="btn btn-primary" target="_blank" rel="noopener" id="tgConnectBtn">Підключитись</a></div>' +
            '</div></div></div>';
        document.body.appendChild(wrap.firstChild);

        var btn = document.getElementById('tgConnectBtn');
        btn.href = url;

        var polling = false;
        btn.addEventListener('click', function () {
            if (polling) { return; }
            polling = true;
            var tries = 0;
            var timer = setInterval(function () {
                tries++;
                if (tries > 36) { clearInterval(timer); polling = false; return; }  // до 3 хвилин
                ask(true, function (res) {
                    if (res && !res.show) {
                        clearInterval(timer);
                        jQuery('#tgConnectModal').modal('hide');
                    }
                });
            }, 5000);
        });

        jQuery('#tgConnectModal').on('hidden.bs.modal', function () {
            jQuery(this).remove();
            modalOpen = false;
        }).modal({ backdrop: 'static', keyboard: false, show: true });
    }

    function start() {
        if (initialUrl) { showModal(initialUrl); }
        if (needCheck) {
            setTimeout(function () {
                ask(false, function (res) {
                    if (res && res.show && res.url) { showModal(res.url); }
                    else if (res && !res.show && modalOpen) { jQuery('#tgConnectModal').modal('hide'); }
                });
            }, 60000);
        }
    }

    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
</script>
<?php endif; ?>
