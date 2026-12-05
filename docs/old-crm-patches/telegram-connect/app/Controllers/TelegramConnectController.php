<?php

// app\Controllers\TelegramConnectController.php
// Питає нову ERM, чи підключив менеджер Telegram-бота «Помічник БТВ». Відповідає JSON для вікна в layout.
// Нічого не пише в базу: результат лежить у сесії (підключено або не потрібно: 1 день; не підключено або збій: 1 година).

namespace AppCont;

class TelegramConnectController
{
    const TTL_DONE = 86400;   // підключено / не потрібно: наступну перевірку робимо через добу
    const TTL_RETRY = 3600;   // не підключено або ERM не відповіла: не частіше ніж раз на годину
    const MIN_GAP = 4;        // не частіше ніж раз на 4 секунди навіть при ручній перевірці (?force=1)

    public function CheckAction()
    {
        // Усе, що надрукують попередження PHP (у старій CRM display_errors увімкнений), не потрапляє у відповідь і не ламає сесію.
        ob_start();

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $now = time();
        $userId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
        $state = isset($_SESSION['tg_connect']) ? $_SESSION['tg_connect'] : null;
        $force = isset($_GET['force']) && $_GET['force'] === '1'; // менеджер щойно натиснув «Підключитись»

        if (!$userId || !defined('ERM_TELEGRAM_KEY') || ERM_TELEGRAM_KEY === '') {
            $this->out(array('show' => false));
        }

        if ($state) {
            $fresh = $state['expires'] > $now && !$force;
            $tooSoon = isset($state['checked_at']) && ($now - $state['checked_at']) < self::MIN_GAP;
            if ($fresh || $tooSoon) {
                $this->out(array('show' => !empty($state['show']), 'url' => isset($state['url']) ? $state['url'] : ''));
            }
        }

        // Мережевий запит робимо без блокування сесії, щоб інші сторінки менеджера не чекали.
        session_write_close();
        $res = $this->askErm($userId);
        session_start();

        if ($res === null) {
            // ERM не відповіла: лишаємо те, що було, і пробуємо через годину.
            $this->store(!empty($state['show']), isset($state['url']) ? $state['url'] : '', self::TTL_RETRY, $now);
            $this->out(array('show' => !empty($state['show']), 'url' => isset($state['url']) ? $state['url'] : ''));
        }

        if (empty($res['required']) || !empty($res['linked'])) {
            $this->store(false, '', self::TTL_DONE, $now);
            $this->out(array('show' => false));
        }

        $url = isset($res['url']) ? $res['url'] : '';
        $this->store(true, $url, self::TTL_RETRY, $now);
        $this->out(array('show' => true, 'url' => $url));
    }

    private function store($show, $url, $ttl, $now)
    {
        $_SESSION['tg_connect'] = array('show' => $show, 'url' => $url, 'expires' => $now + $ttl, 'checked_at' => $now);
    }

    private function askErm($userId)
    {
        $url = rtrim(ERM_TELEGRAM_URL, '/') . '/api/legacy/telegram-status?legacy_id=' . (int) $userId;

        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_HTTPHEADER => array('X-Api-Key: ' . ERM_TELEGRAM_KEY, 'Accept: application/json'),
        ));
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }

        if ($body === false || $code !== 200) {
            return null;
        }

        $data = json_decode($body, true);

        return is_array($data) ? $data : null;
    }

    private function out($data)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/json');
        echo json_encode($data);
        exit;
    }
}
