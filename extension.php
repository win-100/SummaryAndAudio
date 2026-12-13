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
