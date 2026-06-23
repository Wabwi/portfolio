<?php

declare(strict_types=1);

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST, OPTIONS');
    echo json_encode([
        'success' => false,
        'message' => 'Please submit the contact form instead of opening this URL directly.',
    ]);
    exit;
}

function envValue(string $key, ?string $default = null): ?string
{
    static $values = null;

    if ($values === null) {
        $values = [];
        $envPath = __DIR__ . DIRECTORY_SEPARATOR . '.env';

        if (is_readable($envPath)) {
            foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);

                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                    continue;
                }

                [$name, $value] = explode('=', $line, 2);
                $value = trim($value);

                if (
                    (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
                    (str_starts_with($value, "'") && str_ends_with($value, "'"))
                ) {
                    $value = substr($value, 1, -1);
                }

                $values[trim($name)] = $value;
            }
        }
    }

    return $values[$key] ?? getenv($key) ?: $default;
}

function cleanInput(string $value): string
{
    return trim(str_replace(["\r", "\n"], ' ', strip_tags($value)));
}

function smtpRead($socket): string
{
    $data = '';

    while (($line = fgets($socket, 515)) !== false) {
        $data .= $line;

        if (strlen($line) >= 4 && $line[3] === ' ') {
            break;
        }
    }

    return $data;
}

function smtpCommand($socket, string $command, array $expectedCodes): string
{
    fwrite($socket, $command . "\r\n");
    $response = smtpRead($socket);
    $code = (int) substr($response, 0, 3);

    if (!in_array($code, $expectedCodes, true)) {
        $commandName = strtoupper(strtok($command, " \r\n") ?: 'UNKNOWN');
        throw new RuntimeException("SMTP {$commandName} failed with response: " . trim($response));
    }

    return $response;
}

function sendSmtpMail(string $to, string $subject, string $body, string $replyToName, string $replyToEmail): void
{
    $host = envValue('MAIL_HOST');
    $port = (int) envValue('MAIL_PORT', '587');
    $username = envValue('MAIL_USERNAME');
    $password = envValue('MAIL_PASSWORD');
    $encryption = strtolower((string) envValue('MAIL_ENCRYPTION', 'tls'));
    $fromAddress = envValue('MAIL_FROM_ADDRESS', $username);
    $fromName = envValue('MAIL_FROM_NAME', 'Portfolio Contact');

    if (!$host || !$username || !$password || !$fromAddress) {
        throw new RuntimeException('Mail server is not configured.');
    }

    if ($fromName === '${APP_NAME}') {
        $fromName = 'Portfolio Contact';
    }

    $remote = $encryption === 'ssl' ? 'ssl://' . $host : $host;
    $socket = fsockopen($remote, $port, $errno, $errstr, 20);

    if (!$socket) {
        throw new RuntimeException("Unable to connect to mail server {$host}:{$port}. {$errno} {$errstr}");
    }

    stream_set_timeout($socket, 20);

    try {
        $greeting = smtpRead($socket);

        if ((int) substr($greeting, 0, 3) !== 220) {
            throw new RuntimeException('SMTP greeting failed with response: ' . trim($greeting));
        }

        smtpCommand($socket, 'EHLO ' . ($_SERVER['SERVER_NAME'] ?? 'localhost'), [250]);

        if ($encryption === 'tls') {
            smtpCommand($socket, 'STARTTLS', [220]);
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Unable to enable TLS encryption.');
            }
            smtpCommand($socket, 'EHLO ' . ($_SERVER['SERVER_NAME'] ?? 'localhost'), [250]);
        }

        smtpCommand($socket, 'AUTH LOGIN', [334]);
        smtpCommand($socket, base64_encode($username), [334]);
        smtpCommand($socket, base64_encode($password), [235]);
        smtpCommand($socket, 'MAIL FROM:<' . $fromAddress . '>', [250]);
        smtpCommand($socket, 'RCPT TO:<' . $to . '>', [250, 251]);
        smtpCommand($socket, 'DATA', [354]);

        $encodedFromName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        $encodedReplyName = '=?UTF-8?B?' . base64_encode($replyToName) . '?=';

        $headers = [
            'Subject: ' . '=?UTF-8?B?' . base64_encode($subject) . '?=',
            'From: ' . $encodedFromName . ' <' . $fromAddress . '>',
            'Reply-To: ' . $encodedReplyName . ' <' . $replyToEmail . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'X-Mailer: PHP Portfolio Contact Form',
        ];

        $message = implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n.", "\n..", $body);
        smtpCommand($socket, $message . "\r\n.", [250]);
        smtpCommand($socket, 'QUIT', [221]);
    } finally {
        fclose($socket);
    }
}

$name = cleanInput((string) ($_POST['name'] ?? ''));
$email = filter_var((string) ($_POST['email'] ?? ''), FILTER_VALIDATE_EMAIL);
$message = trim(strip_tags((string) ($_POST['message'] ?? '')));

if ($name === '' || !$email || $message === '') {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Please provide your name, a valid email, and a message.']);
    exit;
}

if (mb_strlen($message) > 5000) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Please keep your message under 5000 characters.']);
    exit;
}

$recipient = 'wabwiibraim@gmail.com';
$subject = 'New portfolio message from ' . $name;
$body = "Name: {$name}\nEmail: {$email}\n\nMessage:\n{$message}\n";

try {
    sendSmtpMail($recipient, $subject, $body, $name, $email);
    echo json_encode(['success' => true, 'message' => 'Thanks. Your message has been sent.']);
} catch (Throwable $exception) {
    error_log('Portfolio mail error: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Message could not be sent right now. Please try again later.']);
}
