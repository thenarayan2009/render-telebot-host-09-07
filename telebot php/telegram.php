<?php
/**
 * Lightweight native cURL Telegram Bot API Wrapper
 */

require_once __DIR__ . '/config.php';

class Telegram {
    private $token;
    private $apiUrl;

    public function __construct($token = BOT_TOKEN) {
        $this->token = $token;
        $this->apiUrl = "https://api.telegram.org/bot{$token}/";
    }

    /**
     * Send raw request to Telegram API
     */
    public function apiRequest($method, $parameters = []) {
        $url = $this->apiUrl . $method;
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($parameters));
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // For local env compatibility
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);

        $result = curl_exec($ch);
        if ($result === false) {
            $error = curl_error($ch);
            curl_close($ch);
            error_log("❌ cURL Error in Telegram API ($method): " . $error);
            return false;
        }

        curl_close($ch);
        $response = json_decode($result, true);
        
        if (!isset($response['ok']) || !$response['ok']) {
            error_log("❌ Telegram API Error ($method): " . ($response['description'] ?? 'Unknown error'));
            return false;
        }

        return $response['result'] ?? true;
    }

    /**
     * Send Message
     */
    public function sendMessage($chat_id, $text, $options = []) {
        $params = array_merge([
            'chat_id' => $chat_id,
            'text' => $text,
        ], $options);
        return $this->apiRequest('sendMessage', $params);
    }

    /**
     * Send Photo (supports file_id or URL as string)
     */
    public function sendPhoto($chat_id, $photo, $options = []) {
        $params = array_merge([
            'chat_id' => $chat_id,
            'photo' => $photo,
        ], $options);
        return $this->apiRequest('sendPhoto', $params);
    }

    /**
     * Answer Callback Query
     */
    public function answerCallbackQuery($callback_query_id, $text = '', $show_alert = false) {
        return $this->apiRequest('answerCallbackQuery', [
            'callback_query_id' => $callback_query_id,
            'text' => $text,
            'show_alert' => $show_alert
        ]);
    }

    /**
     * Edit Message Text
     */
    public function editMessageText($chat_id, $message_id, $text, $options = []) {
        $params = array_merge([
            'chat_id' => $chat_id,
            'message_id' => $message_id,
            'text' => $text,
        ], $options);
        return $this->apiRequest('editMessageText', $params);
    }

    /**
     * Edit Message Caption
     */
    public function editMessageCaption($chat_id, $message_id, $caption, $options = []) {
        $params = array_merge([
            'chat_id' => $chat_id,
            'message_id' => $message_id,
            'caption' => $caption,
        ], $options);
        return $this->apiRequest('editMessageCaption', $params);
    }

    /**
     * Delete Message
     */
    public function deleteMessage($chat_id, $message_id) {
        return $this->apiRequest('deleteMessage', [
            'chat_id' => $chat_id,
            'message_id' => $message_id
        ]);
    }

    /**
     * Get Chat Member status in channel
     */
    public function getChatMember($chat_username, $user_id) {
        // Ensure format is @username
        if (strpos($chat_username, '@') !== 0) {
            $chat_username = '@' . $chat_username;
        }
        return $this->apiRequest('getChatMember', [
            'chat_id' => $chat_username,
            'user_id' => $user_id
        ]);
    }

    /**
     * Delete Webhook
     */
    public function deleteWebhook($drop_pending_updates = true) {
        return $this->apiRequest('deleteWebhook', [
            'drop_pending_updates' => $drop_pending_updates
        ]);
    }

    /**
     * Get Updates (Long Polling)
     */
    public function getUpdates($offset = 0, $limit = 100, $timeout = 30) {
        return $this->apiRequest('getUpdates', [
            'offset' => $offset,
            'limit' => $limit,
            'timeout' => $timeout
        ]);
    }
}