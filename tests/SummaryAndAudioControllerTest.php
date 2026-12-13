<?php
error_reporting(E_ERROR);
class Minz_Extension {}
require __DIR__ . '/../Controllers/SummaryAndAudioController.php';
require __DIR__ . '/../extension.php';

// Stub classes and functions required by the controller
class Minz_ActionController {}
class FreshRSS_Context { public static $user_conf; }
class Minz_Request {
    public static $params = [];
    public static function param($name) {
        return self::$params[$name] ?? null;
    }
}
class FreshRSS_Factory {
    public static function createEntryDao() {
        return new class {
            public function searchById($id) {
                return new class {
                    public function content() {
                        return 'Example content';
                    }
                };
            }
        };
    }
}

$controller = new FreshExtension_SummaryAndAudio_Controller();
$controller->view = new class {
    public function _layout($layout) {}
};

// --- Test 1 : summarizeAction sans clé API ---
FreshRSS_Context::$user_conf = (object) [
    'oai_url' => 'https://api.example.com',
    'oai_key' => '',
    'oai_model' => 'my-configured-model',
    'oai_prompt' => 'prompt',
    'oai_prompt_2' => 'prompt2',
    'oai_provider' => 'openai',
    'oai_summary_openai_url' => 'https://api.example.com',
    'oai_summary_openai_key' => '',
    'oai_summary_openai_model' => 'my-configured-model',
];

ob_start();
$controller->summarizeAction();
$output = ob_get_clean();
$data = json_decode($output, true);
$msg = $data['response']['data'] ?? null;

if ($msg !== 'missing config') {
    echo "Expected missing config message, got {$msg}\n";
    exit(1);
}
echo "SummarizeAction reports missing config as expected\n";

// --- Test 2 : synthetic sans clé ---
FreshRSS_Context::$user_conf = (object) [
    'oai_url' => 'https://api.example.com',
    'oai_key' => '',
    'oai_model' => 'syn:large:text',
    'oai_prompt' => 'prompt',
    'oai_prompt_2' => 'prompt2',
    'oai_provider' => 'synthetic',
    'oai_summary_synthetic_url' => 'https://api.example.com/openai/v1',
    'oai_summary_synthetic_key' => '',
    'oai_summary_synthetic_model' => 'syn:large:text',
];

ob_start();
$controller->summarizeAction();
$output = ob_get_clean();
$data = json_decode($output, true);
$msg = $data['response']['data'] ?? null;

if ($msg !== 'missing config') {
    echo "Expected missing config message for synthetic, got {$msg}\n";
    exit(1);
}
echo "SummarizeAction (synthetic) reports missing config as expected\n";

// --- Test 3 : speakAction OpenAI sans clé ---
FreshRSS_Context::$user_conf = (object) [
    'oai_tts_provider' => 'openai',
    'oai_tts_openai_url' => 'https://api.example.com',
    'oai_tts_openai_key' => '',
    'oai_tts_openai_model' => 'gpt-tts-1',
    'oai_tts_openai_voice' => 'alloy',
    'oai_tts_openai_speed' => 1.1,
];

Minz_Request::$params = ['content' => 'Hello world', 'format' => 'mp3'];
ob_start();
$controller->speakAction();
$output = ob_get_clean();
$data = json_decode($output, true);
$msg = $data['response']['data'] ?? null;

if ($msg !== 'missing config') {
    echo "Expected missing config message for OpenAI audio, got {$msg}\n";
    exit(1);
}
echo "SpeakAction (OpenAI) reports missing config as expected\n";

// --- Test 4 : speakAction Runware sans clé ---
FreshRSS_Context::$user_conf = (object) [
    'oai_tts_provider' => 'runware',
    'oai_tts_runware_key' => '',
    'oai_tts_runware_model' => 'heygen:voice@1.0-turbo-free',
    'oai_tts_runware_voice' => '41f17b4ebd334ac99a91c2aada5f86d7',
    'oai_tts_runware_language' => 'fr',
];

Minz_Request::$params = ['content' => 'Hello world', 'format' => 'mp3'];
ob_start();
$controller->speakAction();
$output = ob_get_clean();
$data = json_decode($output, true);
$msg = $data['response']['data'] ?? null;

if ($msg !== 'missing config') {
    echo "Expected missing config message for Runware audio, got {$msg}\n";
    exit(1);
}
echo "SpeakAction (Runware) reports missing config as expected\n";

// --- Test 5 : limite de 5000 caractères pour Runware ---
$method = new ReflectionMethod(FreshExtension_SummaryAndAudio_Controller::class, 'truncateChars');
$method->setAccessible(true);
$long = str_repeat('a', 6000);
$truncated = $method->invoke($controller, $long, 5000);
if (strlen($truncated) !== 5000) {
    echo "truncateChars should keep 5000 chars, got " . strlen($truncated) . "\n";
    exit(1);
}
echo "truncateChars enforces the 5000-character limit for Runware\n";

// --- Test 6 : regex HTTP/2 et HTTP/1.x ---
$pattern = '#HTTP/\d+(?:\.\d+)?\s+(\d+)#';
$headers = ['HTTP/2 200', 'HTTP/1.1 404'];
foreach ($headers as $line) {
    if (!preg_match($pattern, $line, $m) || !is_numeric($m[1])) {
        echo "Regex failed for header: {$line}\n";
        exit(1);
    }
}
echo "Header regex matches HTTP/2 and HTTP/1.x responses\n";

// --- Test 7 : payload Synthetic en mode standard ---
$buildPayload = new ReflectionMethod(FreshExtension_SummaryAndAudio_Controller::class, 'buildSyntheticPayload');
$buildPayload->setAccessible(true);
$syntheticPayload = $buildPayload->invoke($controller, 'syn:large:text', 'prompt système', 'Contenu article');
if (($syntheticPayload['stream'] ?? null) !== false) {
    echo "Synthetic payload must disable streaming\n";
    exit(1);
}
if (($syntheticPayload['temperature'] ?? null) !== 0.3) {
    echo "Synthetic payload must default to temperature 0.3\n";
    exit(1);
}
$warmerPayload = $buildPayload->invoke($controller, 'syn:large:text', 'prompt système', 'Contenu article', 0.7);
if (($warmerPayload['temperature'] ?? null) !== 0.7) {
    echo "Synthetic payload must use the configured temperature\n";
    exit(1);
}
if (($syntheticPayload['messages'][0]['content'] ?? '') !== 'prompt système') {
    echo "Synthetic payload must keep the system prompt\n";
    exit(1);
}
if (strpos($syntheticPayload['messages'][1]['content'] ?? '', 'Contenu article') === false) {
    echo "Synthetic payload must include the article content\n";
    exit(1);
}
echo "Synthetic payload disables streaming and keeps prompt/content\n";

// --- Test 8 : extraction du contenu d'une réponse Synthetic ---
$extract = new ReflectionMethod(FreshExtension_SummaryAndAudio_Controller::class, 'extractSyntheticContent');
$extract->setAccessible(true);

$simple = ['choices' => [['message' => ['content' => "Résumé\n"]]]];
if ($extract->invoke($controller, $simple) !== 'Résumé') {
    echo "extractSyntheticContent should trim choices[0].message.content\n";
    exit(1);
}

$parts = ['choices' => [['message' => ['content' => [
    ['type' => 'text', 'text' => 'A'],
    ['type' => 'text', 'text' => 'B'],
]]]]];
if ($extract->invoke($controller, $parts) !== 'AB') {
    echo "extractSyntheticContent should join content parts\n";
    exit(1);
}

foreach ([['choices' => []], [], null] as $invalid) {
    if ($extract->invoke($controller, $invalid) !== '') {
        echo "extractSyntheticContent should return an empty string for invalid payloads\n";
        exit(1);
    }
}
echo "extractSyntheticContent handles standard payloads and edge cases\n";

// --- Test 9 : température Synthetic lue depuis la config ---
$temperature = new ReflectionMethod(FreshExtension_SummaryAndAudio_Controller::class, 'syntheticTemperature');
$temperature->setAccessible(true);

FreshRSS_Context::$user_conf = (object) ['oai_summary_synthetic_temperature' => '1.5'];
if ($temperature->invoke($controller) !== 1.5) {
    echo "syntheticTemperature should read the configured value\n";
    exit(1);
}
FreshRSS_Context::$user_conf = (object) [];
if ($temperature->invoke($controller) !== 0.3) {
    echo "syntheticTemperature should default to 0.3\n";
    exit(1);
}
FreshRSS_Context::$user_conf = (object) ['oai_summary_synthetic_temperature' => '9'];
if ($temperature->invoke($controller) !== 2.0) {
    echo "syntheticTemperature should clamp to 2\n";
    exit(1);
}
echo "syntheticTemperature defaults to 0.3 and clamps to 0-2\n";

// --- Test 10 : liste de secours des modèles Synthetic ---
$fallback = new ReflectionMethod(SummaryAndAudioExtension::class, 'syntheticModelsFallback');
$fallback->setAccessible(true);
$fallbackModels = $fallback->invoke(null);
if (!is_array($fallbackModels) || !isset($fallbackModels['syn:large:text'])) {
    echo "syntheticModelsFallback should contain the syn:large:text alias\n";
    exit(1);
}
if (array_key_exists('__custom__', $fallbackModels)) {
    echo "syntheticModelsFallback must not contain the custom sentinel\n";
    exit(1);
}
echo "syntheticModelsFallback exposes the known model ids\n";

// --- Test 11 : effort de raisonnement le plus bas ---
if (SummaryAndAudioExtension::lowestReasoningEffort(['none', 'low', 'high']) !== 'none') {
    echo "lowestReasoningEffort should prefer none\n";
    exit(1);
}
if (SummaryAndAudioExtension::lowestReasoningEffort(['low', 'high', 'max']) !== 'low') {
    echo "lowestReasoningEffort should fall back to low\n";
    exit(1);
}
if (SummaryAndAudioExtension::lowestReasoningEffort(['medium', 'xhigh']) !== 'medium') {
    echo "lowestReasoningEffort should return the first declared effort\n";
    exit(1);
}
if (SummaryAndAudioExtension::lowestReasoningEffort([]) !== null) {
    echo "lowestReasoningEffort should return null without efforts\n";
    exit(1);
}
echo "lowestReasoningEffort picks none, then low, then the first declared\n";

// --- Test 12 : reasoning_effort dans le payload Synthetic ---
$effortPayload = $buildPayload->invoke($controller, 'syn:large:text', 'prompt', 'contenu', 0.3, 'low');
if (($effortPayload['reasoning_effort'] ?? null) !== 'low') {
    echo "Synthetic payload should use the computed reasoning effort\n";
    exit(1);
}
$noEffortPayload = $buildPayload->invoke($controller, 'unknown:model', 'prompt', 'contenu', 0.3, null);
if (array_key_exists('reasoning_effort', $noEffortPayload)) {
    echo "Synthetic payload should omit reasoning_effort for unknown models\n";
    exit(1);
}
echo "Synthetic payload applies the model reasoning effort\n";
