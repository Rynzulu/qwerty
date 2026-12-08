<?php
/**
 * British English Phonics Audio API (cPanel / PHP Deployment Support)
 * Serves pre-recorded WAV assets cleanly and optionally invokes Gemini TTS if GEMINI_API_KEY is configured.
 */

require_once __DIR__ . '/../config/AuthHelper.php';

sendApiHeaders('POST, OPTIONS');
requireAuthenticatedUser();

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '{}', true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid JSON payload.']);
    exit;
}

$kind = strtolower(trim((string)($data['kind'] ?? 'word')));
$grapheme = trim((string)($data['grapheme'] ?? ''));
$text = trim((string)($data['text'] ?? ''));
$voiceRaw = trim((string)($data['voiceName'] ?? 'Kore'));
$voiceName = $voiceRaw === 'Zephyr' ? 'Zephyr' : 'Kore';
$voiceDir = strtolower($voiceName);

if ($grapheme === '' && $text === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Phoneme grapheme or text is required.']);
    exit;
}

$baseDirs = [
    realpath(__DIR__ . '/../../phonics-audio'),
    realpath(__DIR__ . '/../../public/phonics-audio'),
];
$phonicsRoot = null;
foreach ($baseDirs as $candidate) {
    if ($candidate && is_dir($candidate)) {
        $phonicsRoot = $candidate;
        break;
    }
}

$phonemeMap = [
    's' => 's', 'ss' => 's', 'ce' => 's', 'ci' => 's', 'cy' => 's', 'c (soft)' => 's',
    'a' => 'a_short', 'a_short' => 'a_short', 't' => 't', 'tt' => 't',
    'i' => 'i_short', 'i_short' => 'i_short', 'p' => 'p', 'pp' => 'p',
    'n' => 'n', 'nn' => 'n', 'kn' => 'n', 'c' => 'k', 'k' => 'k', 'ck' => 'k',
    'e' => 'e_short', 'e_short' => 'e_short', 'ea (short /e/)' => 'e_short',
    'h' => 'h', 'r' => 'r', 'rr' => 'r', 'wr' => 'r',
    'm' => 'm', 'mm' => 'm', 'mb' => 'm', 'd' => 'd', 'dd' => 'd', 'g' => 'g', 'gg' => 'g',
    'o' => 'o_short', 'o_short' => 'o_short', 'u' => 'u_short', 'u_short' => 'u_short',
    'l' => 'l', 'll' => 'l', 'le' => 'l', 'f' => 'f', 'ff' => 'f', 'ph' => 'f', 'b' => 'b', 'bb' => 'b',
    'ai' => 'ai', 'ay' => 'ai', 'a_e' => 'ai', 'a-e' => 'ai', 'a_long' => 'ai',
    'j' => 'j', 'dge' => 'j', 'ge' => 'j', 'g (soft)' => 'j',
    'oa' => 'oa', 'o_e' => 'oa', 'o-e' => 'oa', 'ow (long)' => 'oa', 'o_long' => 'oa',
    'ie' => 'ie', 'igh' => 'ie', 'i_e' => 'ie', 'i-e' => 'ie', 'y (as /ie/)' => 'ie', 'i_long' => 'ie',
    'ee' => 'ee', 'ea' => 'ee', 'e_e' => 'ee', 'y (as /ee/)' => 'ee', 'e_long' => 'ee',
    'or' => 'or', 'aw' => 'or', 'au' => 'or', 'ore' => 'or',
    'z' => 'z', 'zz' => 'z', 'w' => 'w', 'wh' => 'w', 'ng' => 'ng', 'v' => 'v', 've' => 'v',
    'oo (short)' => 'oo_short', 'oo_short' => 'oo_short',
    'oo (long)' => 'oo_long', 'oo_long' => 'oo_long', 'oo' => 'oo_long', 'ew' => 'oo_long',
    'u_e' => 'ue', 'u-e' => 'ue', 'u_long' => 'ue', 'y' => 'y', 'x' => 'x',
    'ch' => 'ch', 'tch' => 'ch', 'sh' => 'sh',
    'th (unvoiced)' => 'th_unvoiced', 'th_unvoiced' => 'th_unvoiced',
    'th (voiced)' => 'th_voiced', 'th_voiced' => 'th_voiced', 'th' => 'th_unvoiced',
    'q' => 'qu', 'qu' => 'qu', 'ou' => 'ou', 'ow' => 'ou', 'oi' => 'oi', 'oy' => 'oi', 'ue' => 'ue',
    'er' => 'er', 'ir' => 'er', 'ur' => 'er', 'ar' => 'ar', 'air' => 'air', 'ear' => 'ear',
    'tion' => 'shun', 'shun' => 'shun',
];

$respondStaticWav = function (string $filePath) use ($voiceName): void {
    $rawWav = @file_get_contents($filePath);
    if ($rawWav !== false && strlen($rawWav) > 44) {
        echo json_encode([
            'success' => true,
            'mimeType' => 'audio/wav',
            'audioBase64' => base64_encode($rawWav),
            'voiceName' => $voiceName,
            'cached' => true,
        ]);
        exit;
    }
};

if ($phonicsRoot !== null) {
    if ($kind === 'phoneme') {
        $norm = strtolower(trim(explode('/', $grapheme !== '' ? $grapheme : $text)[0]));
        $mapped = $phonemeMap[$norm] ?? preg_replace('/[^a-z0-9_-]/', '', $norm);
        if ($mapped !== '') {
            $preferred = $phonicsRoot . DIRECTORY_SEPARATOR . $voiceDir . DIRECTORY_SEPARATOR . basename($mapped) . '.wav';
            $fallback = $phonicsRoot . DIRECTORY_SEPARATOR . 'kore' . DIRECTORY_SEPARATOR . basename($mapped) . '.wav';
            if (is_file($preferred)) {
                $respondStaticWav($preferred);
            } elseif (is_file($fallback)) {
                $respondStaticWav($fallback);
            }
        }
    } elseif ($kind === 'word' && $text !== '') {
        $hash = substr(sha1(strtolower(trim($text))), 0, 16);
        $sentPath = $phonicsRoot . DIRECTORY_SEPARATOR . 'sentences' . DIRECTORY_SEPARATOR . $hash . '.wav';
        if (is_file($sentPath)) {
            $respondStaticWav($sentPath);
        }
        if (!preg_match('/\s/', $text)) {
            $cleanWord = preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($text)));
            if ($cleanWord !== '') {
                $wordPath = $phonicsRoot . DIRECTORY_SEPARATOR . 'words' . DIRECTORY_SEPARATOR . basename($cleanWord) . '.wav';
                if (is_file($wordPath)) {
                    $respondStaticWav($wordPath);
                }
            }
        }
    }
}

http_response_code(404);
echo json_encode([
    'success' => false,
    'message' => 'Pre-recorded phonics audio clip was not found for this item.',
]);
