<?php
class SummaryAndAudioExtension extends Minz_Extension
{
  private static ?array $i18n = null;

  protected array $csp_policies = [
    'default-src' => '*',
  ];

  public function init()
  {
    $this->registerHook('entry_before_display', array($this, 'addSummaryButton'));
    $this->registerController('SummaryAndAudio');
    Minz_View::appendStyle($this->getFileUrl('style.css', 'css'));
    Minz_View::appendScript($this->getFileUrl('axios.js', 'js'));
    Minz_View::appendScript($this->getFileUrl('marked.js', 'js'));
    Minz_View::appendScript($this->getFileUrl('script.js', 'js'));
  }

  public function addSummaryButton($entry)
  {
    $url_summary = Minz_Url::display(array(
      'c' => 'SummaryAndAudio',
      'a' => 'summarize',
      'params' => array(
        'id' => $entry->id()
      )
    ));
    $url_more = Minz_Url::display(array(
      'c' => 'SummaryAndAudio',
      'a' => 'summarize',
      'params' => array(
        'id' => $entry->id(),
        'more' => 1
      )
    ));
    $has_more = trim((string)FreshRSS_Context::$user_conf->oai_prompt_2) !== '';

    $url_tts = Minz_Url::display(array(
      'c' => 'SummaryAndAudio',
      'a' => 'speak'
    ));
    $icon_tts_play = str_replace('<svg ', '<svg class="oai-tts-icon oai-tts-play" ', file_get_contents(__DIR__ . '/static/img/play.svg'));
    $icon_tts_pause = str_replace('<svg ', '<svg class="oai-tts-icon oai-tts-pause" ', file_get_contents(__DIR__ . '/static/img/pause.svg'));
    $icon = str_replace('<svg ', '<svg class="oai-summary-icon" ', file_get_contents(__DIR__ . '/static/img/summary.svg'));
    $icon_summary_play = str_replace('<svg ', '<svg class="oai-summary-read-icon oai-summary-read-play" ', file_get_contents(__DIR__ . '/static/img/play.svg'));
    $icon_summary_pause = str_replace('<svg ', '<svg class="oai-summary-read-icon oai-summary-read-pause" ', file_get_contents(__DIR__ . '/static/img/pause.svg'));

    $paragraph_button = '<button data-request="' . $url_tts . '" class="oai-tts-btn oai-tts-paragraph" aria-label="' . self::t('read_paragraph') . '" title="' . self::t('read_paragraph') . '">'
      . $icon_tts_play . $icon_tts_pause . '</button>';
    $article_content = preg_replace('/<p\b([^>]*)>/', '<p$1>' . $paragraph_button, $entry->content());
    $attrs = [
      'data-read' => self::t('read'),
      'data-pause' => self::t('pause'),
      'data-preparing-request' => self::t('preparing_request'),
      'data-pending-openai' => self::t('pending_openai'),
      'data-pending-ollama' => self::t('pending_ollama'),
      'data-pending-synthetic' => self::t('pending_synthetic'),
      'data-preparing-audio' => self::t('preparing_audio'),
      'data-audio-failed' => self::t('audio_failed'),
      'data-receiving-answer' => self::t('receiving_answer'),
      'data-request-failed' => self::t('request_failed'),
      'data-missing-config' => self::t('missing_config'),
    ];
    $attr_str = '';
    foreach ($attrs as $name => $value) {
      $attr_str .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES) . '"';
    }

    $entry->_content(
        '<div class="oai-summary-wrap"' . $attr_str . '>'
        . '<button data-request="' . $url_tts . '" class="oai-tts-btn btn btn-small" aria-label="' . self::t('read') . '" title="' . self::t('read') . '">' . $icon_tts_play . $icon_tts_pause . '</button>'
        . '<button data-request="' . $url_summary . '" class="oai-summary-btn btn btn-small" aria-label="' . self::t('summarize') . '" title="' . self::t('summarize') . '">'
        . $icon . '</button>'
        . '<div class="oai-summary-box">'
        . '<div class="oai-summary-loader"></div>'
        . '<div class="oai-summary-log"></div>'
        . '<button data-request="' . $url_tts . '" class="oai-summary-read-btn btn btn-small" aria-label="' . self::t('read_summary') . '" title="' . self::t('read_summary') . '">'
        . $icon_summary_play . $icon_summary_pause . '</button>'
        . '<div class="oai-summary-content"></div>'
        . ($has_more ? '<button data-request="' . $url_more . '" class="oai-summary-btn oai-summary-more btn btn-small" aria-label="' . self::t('longer_summary') . '" title="' . self::t('longer_summary') . '">+</button>' : '')
        . '</div>'
        . '<div class="oai-summary-article">' . $article_content . '</div>'
        . '</div>'
      );
    return $entry;
  }

  public static function t(string $key): string
  {
    if (self::$i18n === null) {
      $lang = FreshRSS_Context::$user_conf->language ?? 'en';
      $file = __DIR__ . '/i18n/' . $lang . '.php';
      if (!is_file($file)) {
        $file = __DIR__ . '/i18n/en.php';
      }
      self::$i18n = include $file;
    }
    return self::$i18n[$key] ?? $key;
  }

  // Catalogue des modèles Synthetic (id => libellé + efforts de raisonnement),
  // récupéré depuis l'API et mis en cache 24 h. Repli sur une liste statique
  // si l'API est injoignable : la configuration reste fonctionnelle.
  private static function syntheticModelsCatalog(string $url, string $key, string $requiredModel = ''): array
  {
    $endpoint = rtrim($url !== '' ? $url : 'https://api.synthetic.new/openai/v1', '/');
    if (!preg_match('#/openai/v\d+/?$#', $endpoint)) {
      $endpoint .= '/openai/v1';
    }
    $endpoint .= '/models';

    $cacheFile = sys_get_temp_dir() . '/sai-synthetic-models-' . md5($endpoint) . '.json';
    $cached = self::readSyntheticModelsCache($cacheFile);

    if ($cached !== null) {
      // Cache frais et modèle présent : on évite l'appel réseau. Un modèle
      // inconnu force un rafraîchissement, pour récupérer les nouveautés.
      $isFresh = ($cached['expires'] ?? 0) > time();
      $hasModel = $requiredModel === '' || (
        isset($cached['models'][$requiredModel]['efforts'])
        && is_array($cached['models'][$requiredModel]['efforts'])
      );
      if ($isFresh && $hasModel) {
        return $cached['models'];
      }
    }

    $catalog = self::fetchSyntheticModels($endpoint, $key);
    if ($catalog === null) {
      return $cached['models'] ?? self::syntheticModelsFallback();
    }

    @file_put_contents($cacheFile, json_encode([
      'expires' => time() + 86400,
      'models' => $catalog,
    ]));
    return $catalog;
  }

  private static function readSyntheticModelsCache(string $cacheFile): ?array
  {
    if (!is_file($cacheFile)) {
      return null;
    }
    $raw = @file_get_contents($cacheFile);
    if ($raw === false) {
      return null;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || !isset($decoded['models']) || !is_array($decoded['models'])) {
      return null;
    }
    return $decoded;
  }

  // Libellés pour la liste déroulante de configuration (id => libellé).
  public static function syntheticModels(string $url = '', string $key = ''): array
  {
    $labels = [];
    foreach (self::syntheticModelsCatalog($url, $key) as $id => $meta) {
      $labels[$id] = is_array($meta) ? (string)($meta['label'] ?? $id) : (string)$meta;
    }
    return $labels;
  }

  // Effort de raisonnement le plus bas annoncé par l'API pour ce modèle
  // ("none" ou "low" en priorité), null si le modèle est inconnu.
  public static function syntheticReasoningEffort(string $url, string $key, string $modelId): ?string
  {
    if ($modelId === '') {
      return null;
    }
    $catalog = self::syntheticModelsCatalog($url, $key, $modelId);
    $efforts = $catalog[$modelId]['efforts'] ?? [];
    return is_array($efforts) ? self::lowestReasoningEffort($efforts) : null;
  }

  public static function lowestReasoningEffort(array $efforts): ?string
  {
    $efforts = array_values(array_filter($efforts, function ($effort) {
      return is_string($effort) && $effort !== '';
    }));
    if ($efforts === []) {
      return null;
    }
    foreach (['none', 'low'] as $preferred) {
      if (in_array($preferred, $efforts, true)) {
        return $preferred;
      }
    }
    return $efforts[0];
  }

  private static function fetchSyntheticModels(string $endpoint, string $key): ?array
  {
    if (!function_exists('curl_init')) {
      return null;
    }

    $headers = ['Accept: application/json'];
    if ($key !== '') {
      $headers[] = 'Authorization: Bearer ' . $key;
    }

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_HTTPHEADER => $headers,
      CURLOPT_CONNECTTIMEOUT => 2,
      CURLOPT_TIMEOUT => 4,
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false || $status < 200 || $status >= 300) {
      return null;
    }

    $decoded = json_decode($body, true);
    if (!is_array($decoded) || !isset($decoded['data']) || !is_array($decoded['data'])) {
      return null;
    }

    $models = [];
    foreach ($decoded['data'] as $item) {
      if (!is_array($item) || empty($item['id'])) {
        continue;
      }
      $id = (string)$item['id'];
      $efforts = $item['reasoning_parameters']['efforts'] ?? [];
      $models[$id] = [
        'label' => self::syntheticModelLabel($id, $item),
        'efforts' => is_array($efforts)
          ? array_values(array_map('strval', array_filter($efforts, 'is_string')))
          : [],
      ];
    }

    return $models !== [] ? $models : null;
  }

  private static function syntheticModelLabel(string $id, array $item): string
  {
    $displayName = trim((string)($item['display_name'] ?? ''));
    $aliasOf = trim((string)($item['alias_of'] ?? ''));

    if (strpos($id, 'hf:') === 0) {
      $name = $displayName !== '' ? $displayName : $id;
      return $name . ' — ' . $id;
    }
    // Alias Synthetic (syn:, infinite:) : id puis modèle réel.
    $modelName = $aliasOf !== '' ? $aliasOf : ($displayName !== '' && $displayName !== $id ? $displayName : '');
    return $modelName !== '' ? $id . ' — ' . $modelName : $id;
  }

  // Liste de secours si l'API ne répond pas (état de décembre 2026).
  private static function syntheticModelsFallback(): array
  {
    return [
      'syn:large:text' => ['label' => 'syn:large:text — DeepSeek V4.1 Flash', 'efforts' => ['none', 'low', 'high', 'xhigh', 'max']],
      'syn:small:text' => ['label' => 'syn:small:text — GLM 4.7 Flash', 'efforts' => ['none', 'low', 'medium', 'high']],
      'syn:large:vision' => ['label' => 'syn:large:vision — Kimi K3.1 Pro', 'efforts' => ['low', 'high', 'max']],
      'syn:small:vision' => ['label' => 'syn:small:vision — Inkling 2 Mini', 'efforts' => ['low', 'medium', 'xhigh']],
      'infinite:small:vision' => ['label' => 'infinite:small:vision — DeepSeek V4.1 Flash', 'efforts' => ['none', 'low', 'high', 'xhigh', 'max']],
      'hf:openai/gpt-oss-120b' => ['label' => 'GPT-OSS 120B — hf:openai/gpt-oss-120b', 'efforts' => ['none', 'low', 'medium', 'high']],
      'hf:Amazon-FMR/Ergo' => ['label' => 'Amazon Ergo — hf:Amazon-FMR/Ergo', 'efforts' => ['low', 'medium', 'high', 'xhigh', 'max']],
      'hf:zai-org/GLM-5.3' => ['label' => 'GLM 5.3 — hf:zai-org/GLM-5.3', 'efforts' => ['low', 'high', 'max']],
      'hf:zai-org/GLM-5.3-Flash' => ['label' => 'GLM 5.3 Flash — hf:zai-org/GLM-5.3-Flash', 'efforts' => ['low', 'high', 'max']],
      'hf:deepseek-ai/DeepSeek-V4.1-Flash-1017' => ['label' => 'DeepSeek V4.1 Flash 10/17 — hf:deepseek-ai/DeepSeek-V4.1-Flash-1017', 'efforts' => ['none', 'low', 'high', 'xhigh', 'max']],
      'hf:moonshotai/Kimi-K3.1-Pro' => ['label' => 'Kimi K3.1 Pro — hf:moonshotai/Kimi-K3.1-Pro', 'efforts' => ['low', 'high', 'max']],
      'hf:Qwen/Qwen3.8-27B' => ['label' => 'Qwen 3.8 27B — hf:Qwen/Qwen3.8-27B', 'efforts' => ['low', 'medium', 'xhigh']],
      'hf:thinkingmachines/Inkling-2-Mini' => ['label' => 'Inkling 2 Mini — hf:thinkingmachines/Inkling-2-Mini', 'efforts' => ['low', 'medium', 'xhigh']],
      'hf:zai-org/GLM-4.7-Flash' => ['label' => 'GLM 4.7 Flash — hf:zai-org/GLM-4.7-Flash', 'efforts' => ['none', 'low', 'medium', 'high']],
    ];
  }

  public function handleConfigureAction()
  {
    if (Minz_Request::isPost()) {
      // Section résumé (deux providers indépendants + synthetic)
      FreshRSS_Context::$user_conf->oai_provider = Minz_Request::param('oai_provider', 'openai');
      FreshRSS_Context::$user_conf->oai_prompt   = Minz_Request::param('oai_prompt', '');
      FreshRSS_Context::$user_conf->oai_prompt_2 = Minz_Request::param('oai_prompt_2', '');

      // Configuration OpenAI
      FreshRSS_Context::$user_conf->oai_summary_openai_url   = Minz_Request::param('oai_summary_openai_url', 'https://api.openai.com');
      FreshRSS_Context::$user_conf->oai_summary_openai_key   = Minz_Request::param('oai_summary_openai_key', '');
      FreshRSS_Context::$user_conf->oai_summary_openai_model = Minz_Request::param('oai_summary_openai_model', '');

      // Configuration Ollama (clé optionnelle)
      FreshRSS_Context::$user_conf->oai_summary_ollama_url   = Minz_Request::param('oai_summary_ollama_url', '');
      FreshRSS_Context::$user_conf->oai_summary_ollama_key   = Minz_Request::param('oai_summary_ollama_key', '');
      FreshRSS_Context::$user_conf->oai_summary_ollama_model = Minz_Request::param('oai_summary_ollama_model', '');

      // Configuration Synthetic
      FreshRSS_Context::$user_conf->oai_summary_synthetic_url = Minz_Request::param('oai_summary_synthetic_url', 'https://api.synthetic.new/openai/v1');
      FreshRSS_Context::$user_conf->oai_summary_synthetic_key = Minz_Request::param('oai_summary_synthetic_key', '');
      $syntheticModel = Minz_Request::param('oai_summary_synthetic_model', '');
      if ($syntheticModel === '__custom__') {
        $syntheticModel = trim((string)Minz_Request::param('oai_summary_synthetic_model_custom', ''));
      }
      FreshRSS_Context::$user_conf->oai_summary_synthetic_model = trim((string)$syntheticModel);

      $syntheticTemperature = Minz_Request::param('oai_summary_synthetic_temperature', '0.3');
      if (!is_numeric($syntheticTemperature)) {
        $syntheticTemperature = 0.3;
      }
      FreshRSS_Context::$user_conf->oai_summary_synthetic_temperature = max(0, min(2, (float)$syntheticTemperature));

      // Section audio (deux configurations indépendantes)
      FreshRSS_Context::$user_conf->oai_tts_provider = Minz_Request::param('oai_tts_provider', 'openai');

      // Configuration OpenAI
      FreshRSS_Context::$user_conf->oai_tts_openai_url   = Minz_Request::param('oai_tts_openai_url', 'https://api.openai.com');
      FreshRSS_Context::$user_conf->oai_tts_openai_key   = Minz_Request::param('oai_tts_openai_key', '');
      FreshRSS_Context::$user_conf->oai_tts_openai_model = Minz_Request::param('oai_tts_openai_model', '');
      FreshRSS_Context::$user_conf->oai_tts_openai_voice = Minz_Request::param('oai_tts_openai_voice', '');
      $speed = (float)Minz_Request::param('oai_tts_openai_speed', 1.1);
      if ($speed < 0.5 || $speed > 4) {
        $speed = 1.1;
      }
      FreshRSS_Context::$user_conf->oai_tts_openai_speed = $speed;

      // Configuration Runware (les deux champs model/voice passent par des listes complétées ;
      // on garde la valeur telle quelle)
      FreshRSS_Context::$user_conf->oai_tts_runware_key    = Minz_Request::param('oai_tts_runware_key', '');
      FreshRSS_Context::$user_conf->oai_tts_runware_model  = trim((string)Minz_Request::param('oai_tts_runware_model', ''));
      FreshRSS_Context::$user_conf->oai_tts_runware_voice  = trim((string)Minz_Request::param('oai_tts_runware_voice', ''));
      FreshRSS_Context::$user_conf->oai_tts_runware_language = Minz_Request::param('oai_tts_runware_language', 'fr');

      FreshRSS_Context::$user_conf->save();
    }
  }
}
