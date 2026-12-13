<?php

class FreshExtension_SummaryAndAudio_Controller extends Minz_ActionController
{
  public function summarizeAction()
  {
    $this->view->_layout(false);

    $oai_provider = FreshRSS_Context::$user_conf->oai_provider ?: 'openai';

    if ($oai_provider === 'ollama') {
      $oai_url = FreshRSS_Context::$user_conf->oai_summary_ollama_url
        ?: FreshRSS_Context::$user_conf->oai_url;
      $oai_key = FreshRSS_Context::$user_conf->oai_summary_ollama_key
        ?: FreshRSS_Context::$user_conf->oai_key;
      $oai_model = FreshRSS_Context::$user_conf->oai_summary_ollama_model
        ?: FreshRSS_Context::$user_conf->oai_model;
    } elseif ($oai_provider === 'synthetic') {
      $oai_url = FreshRSS_Context::$user_conf->oai_summary_synthetic_url
        ?: 'https://api.synthetic.new/openai/v1';
      $oai_key = FreshRSS_Context::$user_conf->oai_summary_synthetic_key;
      $oai_model = FreshRSS_Context::$user_conf->oai_summary_synthetic_model
        ?: 'syn:large:text';
    } else {
      $oai_url = FreshRSS_Context::$user_conf->oai_summary_openai_url
        ?: FreshRSS_Context::$user_conf->oai_url;
      $oai_key = FreshRSS_Context::$user_conf->oai_summary_openai_key
        ?: FreshRSS_Context::$user_conf->oai_key;
      $oai_model = FreshRSS_Context::$user_conf->oai_summary_openai_model
        ?: FreshRSS_Context::$user_conf->oai_model;
    }

    $oai_prompt_base = FreshRSS_Context::$user_conf->oai_prompt;
    $oai_prompt_more = FreshRSS_Context::$user_conf->oai_prompt_2;
    $use_more = Minz_Request::param('more');
    $oai_prompt = $use_more ? $oai_prompt_more : $oai_prompt_base;

    $missingKey = $this->isEmpty($oai_key);
    if ($oai_provider === 'ollama') {
      // Clé optionnelle pour Ollama (proxy interne)
      $missingKey = false;
    }

    if (
      $this->isEmpty($oai_url) ||
      $missingKey ||
      $this->isEmpty($oai_model) ||
      $this->isEmpty($oai_prompt)
    ) {
      header('Content-Type: application/json');
      echo json_encode(array(
        'response' => array(
          'data' => 'missing config',
          'error' => 'configuration'
        ),
        'status' => 200
      ));
      return;
    }

    $entry_id = Minz_Request::param('id');
    $entry_dao = FreshRSS_Factory::createEntryDao();
    $entry = $entry_dao->searchById($entry_id);

    if ($entry === null) {
      header('Content-Type: application/json');
      echo json_encode(array('status' => 404));
      return;
    }

    $content = $entry->content();
    $markdownContent = $this->htmlToMarkdown($content);

    $oai_url = rtrim($oai_url, '/');
    $synthetic_payload = null;

    if ($oai_provider === 'ollama') {
      $payload = json_encode([
        'model' => $oai_model,
        'system' => $oai_prompt,
        'prompt' => $markdownContent,
        'stream' => true,
      ]);
      $summaryUrl = rtrim($oai_url, '/') . '/api/generate';
    } elseif ($oai_provider === 'synthetic') {
      // URL de base de Synthetic : OpenAI-compatible, inclut /openai/v1
      $synthetic_base_url = $oai_url;
      if (!preg_match('#/openai/v\d+/?$#', $oai_url)) {
        $oai_url .= '/openai/v1';
      }
      // Mode standard (pas de streaming) : la réponse complète est renvoyée
      // en une fois, puis affichée d'un bloc. Le flux SSE produisait des
      // rendus markdown incohérents sur les réponses partielles.
      // reasoning_effort est calé sur les capacités du modèle ("none" ou
      // "low" en priorité) ; un repli "low" reste en place si l'API refuse.
      $synthetic_payload = $this->buildSyntheticPayload(
        $oai_model,
        $oai_prompt,
        $markdownContent,
        $this->syntheticTemperature(),
        SummaryAndAudioExtension::syntheticReasoningEffort($synthetic_base_url, (string)$oai_key, (string)$oai_model)
      );
      $payload = json_encode($synthetic_payload);
      $summaryUrl = $oai_url . '/chat/completions';
    } else {
      if (!preg_match('/\/v\d+\/?$/', $oai_url)) {
        $oai_url .= '/v1';
      }
      $payload = json_encode([
        'model' => $oai_model,
        'input' => [
          [ 'role' => 'system', 'content' => $oai_prompt ],
          [ 'role' => 'user', 'content' => "input: \n" . $markdownContent ],
        ],
        'reasoning' => [ 'effort' => 'minimal' ],
        'max_output_tokens' => 2048,
        'temperature' => 1,
        'stream' => true,
      ]);
      $summaryUrl = $oai_url . '/responses';
    }

    $headers = [
      'Content-Type: application/json',
    ];
    if (!$this->isEmpty($oai_key)) {
      $headers[] = 'Authorization: Bearer ' . $oai_key;
    }

    header('X-Summary-Provider: ' . $oai_provider);

    // Synthetic : requête standard, réponse JSON complète rendue d'un bloc.
    // Le résumé long (bouton +) laisse plus de temps au modèle.
    if ($oai_provider === 'synthetic' && is_array($synthetic_payload)) {
      $this->summarizeSynthetic($summaryUrl, $headers, $synthetic_payload, $use_more ? 120 : 60);
      return;
    }

    $headersSent = false;
    $statusCode = 0;
    $respContentType = '';
    $errorBody = '';

    // Exécute la requête vers le fournisseur en relayant le flux au navigateur.
    $sendRequest = function ($payload) use (&$headersSent, &$statusCode, &$respContentType, &$errorBody, $summaryUrl, $headers) {
      $headersSent = false;
      $statusCode = 0;
      $respContentType = '';
      $errorBody = '';

      $ch = curl_init($summaryUrl);
      curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HEADERFUNCTION => function ($curl, $header) use (&$statusCode, &$respContentType) {
          $len = strlen($header);
          if (preg_match('#HTTP/\d+(?:\.\d+)?\s+(\d+)#', $header, $m)) {
            $statusCode = (int)$m[1];
          } elseif (stripos($header, 'Content-Type:') === 0) {
            $respContentType = trim(substr($header, 13));
          }
          return $len;
        },
        CURLOPT_WRITEFUNCTION => function ($curl, $data) use (&$headersSent, &$statusCode, &$respContentType, &$errorBody) {
          if (!$headersSent) {
            if ($statusCode >= 200 && $statusCode < 300) {
              $type = $respContentType ?: 'text/plain';
              header('Content-Type: ' . $type);
              header('Cache-Control: no-cache');
            } else {
              header('Content-Type: application/json', true, $statusCode ?: 500);
            }
            $headersSent = true;
          }
          if ($statusCode >= 200 && $statusCode < 300) {
            echo $data;
            if (function_exists('ob_flush')) {
              @ob_flush();
            }
            flush();
          } else {
            $errorBody .= $data;
          }
          return strlen($data);
        },
      ]);

      $result = curl_exec($ch);
      if ($result === false && !$headersSent) {
        $errorBody = curl_error($ch);
      }
      curl_close($ch);

      return $result !== false && $statusCode >= 200 && $statusCode < 300;
    };

    $ok = $sendRequest($payload);

    if (!$ok) {
      if (!$headersSent) {
        header('Content-Type: application/json', true, $statusCode ?: 500);
      }
      $msg = 'Summary request failed';
      $decoded = json_decode($errorBody, true);
      if ($decoded && isset($decoded['error']['message'])) {
        $msg = $decoded['error']['message'];
      }
      echo json_encode(array(
        'response' => array(
          'data' => '',
          'error' => $msg,
        ),
        'status' => $statusCode ?: 500,
      ));
    }
    return;
  }

  // Construit le payload OpenAI-compatible du fournisseur Synthetic, en mode
  // standard (stream désactivé).
  private function buildSyntheticPayload($model, $prompt, $markdownContent, $temperature = 0.3, $reasoningEffort = 'none')
  {
    $payload = [
      'model' => $model,
      'messages' => [
        [ 'role' => 'system', 'content' => $prompt ],
        [ 'role' => 'user', 'content' => "input: \n" . $markdownContent ],
      ],
      'max_tokens' => 2048,
      'temperature' => $temperature,
      'stream' => false,
    ];
    // Omis quand le modèle est inconnu : on laisse la valeur par défaut de l'API.
    if (is_string($reasoningEffort) && $reasoningEffort !== '') {
      $payload['reasoning_effort'] = $reasoningEffort;
    }
    return $payload;
  }

  // Température configurée pour Synthetic (0 à 2, 0.3 par défaut).
  private function syntheticTemperature()
  {
    $value = FreshRSS_Context::$user_conf->oai_summary_synthetic_temperature ?? null;
    if ($value === null || $value === '' || !is_numeric($value)) {
      return 0.3;
    }
    return max(0, min(2, (float)$value));
  }

  // Extrait le texte du résumé depuis une réponse chat/completions standard.
  private function extractSyntheticContent($decoded)
  {
    if (!is_array($decoded)) {
      return '';
    }
    $choices = $decoded['choices'] ?? null;
    if (!is_array($choices) || !isset($choices[0]) || !is_array($choices[0])) {
      return '';
    }
    $message = $choices[0]['message'] ?? null;
    if (!is_array($message)) {
      return '';
    }
    $content = $message['content'] ?? '';
    if (is_array($content)) {
      $parts = [];
      foreach ($content as $part) {
        if (is_string($part)) {
          $parts[] = $part;
        } elseif (is_array($part) && isset($part['text']) && is_string($part['text'])) {
          $parts[] = $part['text'];
        }
      }
      $content = implode('', $parts);
    }
    return is_string($content) ? trim($content) : '';
  }

  // Exécute une requête JSON bufferisée (sans streaming).
  private function postJson($url, array $payload, array $headers, $timeout = 60)
  {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
      CURLOPT_POST => true,
      CURLOPT_HTTPHEADER => $headers,
      CURLOPT_POSTFIELDS => json_encode($payload),
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_CONNECTTIMEOUT => 15,
      CURLOPT_TIMEOUT => $timeout,
    ]);

    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = $body === false ? curl_error($ch) : '';
    curl_close($ch);

    return [
      'body' => $body === false ? '' : (string)$body,
      'status' => $status,
      'error' => $error,
    ];
  }

  private function respondSummary($data, $error, $status)
  {
    header('Content-Type: application/json', true, $status);
    header('Cache-Control: no-cache');
    echo json_encode(array(
      'response' => array(
        'data' => (string)$data,
        'error' => $error,
      ),
      'status' => $status,
    ));
  }

  // Résumé Synthetic en mode standard : une requête, une réponse complète.
  private function summarizeSynthetic($summaryUrl, array $headers, array $payload, $timeout = 60)
  {
    $attemptPayload = $payload;

    for ($attempt = 0; $attempt < 2; $attempt++) {
      $result = $this->postJson($summaryUrl, $attemptPayload, $headers, $timeout);
      $ok = $result['error'] === '' && $result['status'] >= 200 && $result['status'] < 300;

      if ($ok) {
        $content = $this->extractSyntheticContent(json_decode($result['body'], true));
        if ($content === '') {
          $this->respondSummary('', 'Empty summary response', 502);
          return;
        }
        $this->respondSummary($content, null, 200);
        return;
      }

      // Repli : si l'API refuse reasoning_effort "none", on retente avec "low".
      if (
        $attempt === 0 &&
        in_array($result['status'], [400, 422], true) &&
        stripos($result['body'], 'reasoning_effort') !== false
      ) {
        $attemptPayload['reasoning_effort'] = 'low';
        continue;
      }

      $msg = 'Summary request failed';
      $decoded = json_decode($result['body'], true);
      if (is_array($decoded) && isset($decoded['error']['message'])) {
        $msg = $decoded['error']['message'];
      } elseif ($result['error'] !== '') {
        $msg = $result['error'];
      }
      $this->respondSummary('', $msg, $result['status'] ?: 500);
      return;
    }
  }

  public function speakAction()
  {
    $this->view->_layout(false);

    $provider = FreshRSS_Context::$user_conf->oai_tts_provider
      ?: 'openai';

    if ($provider === 'runware') {
      $this->speakWithRunware();
      return;
    }

    // Par défaut : OpenAI
    $oai_url = FreshRSS_Context::$user_conf->oai_tts_openai_url
      ?: FreshRSS_Context::$user_conf->oai_tts_url
      ?: FreshRSS_Context::$user_conf->oai_url;
    $oai_key = FreshRSS_Context::$user_conf->oai_tts_openai_key
      ?: FreshRSS_Context::$user_conf->oai_tts_key
      ?: FreshRSS_Context::$user_conf->oai_key;
    $tts_model = FreshRSS_Context::$user_conf->oai_tts_openai_model
      ?: FreshRSS_Context::$user_conf->oai_tts_model;
    $voice = FreshRSS_Context::$user_conf->oai_tts_openai_voice
      ?: FreshRSS_Context::$user_conf->oai_tts_voice
      ?: FreshRSS_Context::$user_conf->oai_voice;
    $speed = FreshRSS_Context::$user_conf->oai_tts_openai_speed
      ?: FreshRSS_Context::$user_conf->oai_tts_speed
      ?: FreshRSS_Context::$user_conf->oai_speed;
    if ($speed === null || !is_numeric($speed)) {
      $speed = 1.1;
    }
    $speed = max(0.5, min(4, (float)$speed));
    $content = Minz_Request::param('content');
    $format = Minz_Request::param('format');
    $format = in_array($format, ['mp3', 'ogg', 'opus']) ? $format : 'opus';

    if (
      $this->isEmpty($oai_url) ||
      $this->isEmpty($oai_key) ||
      $this->isEmpty($tts_model) ||
      $this->isEmpty($voice) ||
      $this->isEmpty($content)
    ) {
      header('Content-Type: application/json');
      echo json_encode(array(
        'response' => array(
          'data' => 'missing config',
          'error' => 'configuration'
        ),
        'status' => 200
      ));
      return;
    }

    $oai_url = rtrim($oai_url, '/');
    if (!preg_match('/\/v\d+\/?$/', $oai_url)) {
      $oai_url .= '/v1';
    }
    $tts_url = $oai_url . '/audio/speech';

    $headersSent = false;
    $statusCode = 0;
    $respContentType = '';
    $errorBody = '';

    $ch = curl_init($tts_url);
    $payload = json_encode([
      'model' => $tts_model,
      'voice' => $voice,
      'speed' => $speed,
      'input' => $content,
      'format' => $format,
    ]);
    curl_setopt_array($ch, [
      CURLOPT_POST => true,
      CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $oai_key,
      ],
      CURLOPT_POSTFIELDS => $payload,
      CURLOPT_HEADERFUNCTION => function ($curl, $header) use (&$statusCode, &$respContentType) {
        $len = strlen($header);
        if (preg_match('#HTTP/\d+(?:\.\d+)?\s+(\d+)#', $header, $m)) {
          $statusCode = (int)$m[1];
        } elseif (stripos($header, 'Content-Type:') === 0) {
          $respContentType = trim(substr($header, 13));
        }
        return $len;
      },
      CURLOPT_WRITEFUNCTION => function ($curl, $data) use (&$headersSent, &$statusCode, &$respContentType, &$errorBody) {
        if (!$headersSent) {
          if ($statusCode >= 200 && $statusCode < 300) {
            $type = $respContentType ?: 'audio/ogg';
            header('Content-Type: ' . $type);
            header('Cache-Control: no-cache');
          } else {
            header('Content-Type: application/json', true, $statusCode ?: 500);
          }
          $headersSent = true;
        }
        if ($statusCode >= 200 && $statusCode < 300) {
          echo $data;
          if (function_exists('ob_flush')) {
            @ob_flush();
          }
          flush();
        } else {
          $errorBody .= $data;
        }
        return strlen($data);
      },
    ]);

    $result = curl_exec($ch);
    if ($result === false && !$headersSent) {
      $errorBody = curl_error($ch);
    }
    curl_close($ch);

    if ($result === false || $statusCode < 200 || $statusCode >= 300) {
      if (!$headersSent) {
        header('Content-Type: application/json', true, $statusCode ?: 500);
      }
      $msg = 'Audio request failed';
      $decoded = json_decode($errorBody, true);
      if ($decoded && isset($decoded['error']['message'])) {
        $msg = $decoded['error']['message'];
      } elseif ($decoded && isset($decoded['errors'][0]['message'])) {
        $msg = $decoded['errors'][0]['message'];
      }
      echo json_encode(array(
        'response' => array(
          'data' => '',
          'error' => $msg,
        ),
        'status' => $statusCode ?: 500,
      ));
    }
    return;
  }

  private function speakWithRunware()
  {
    $content = Minz_Request::param('content');

    // Format unique MP3 : au mieux compatible avec les navigateurs
    $outputFormat = 'MP3';

    // Trim global pour respecter la limite de 5000 caractères du modèle
    $content = $this->truncateChars($content ?? '', 5000);

    $apiKey = FreshRSS_Context::$user_conf->oai_tts_runware_key
      ?: FreshRSS_Context::$user_conf->oai_tts_key;
    $model = FreshRSS_Context::$user_conf->oai_tts_runware_model
      ?: FreshRSS_Context::$user_conf->oai_tts_model
      ?: 'heygen:voice@1.0-turbo-free';
    $voice = FreshRSS_Context::$user_conf->oai_tts_runware_voice
      ?: FreshRSS_Context::$user_conf->oai_tts_voice
      ?: '41f17b4ebd334ac99a91c2aada5f86d7'; // Cecily
    $language = FreshRSS_Context::$user_conf->oai_tts_runware_language
      ?: FreshRSS_Context::$user_conf->oai_tts_language
      ?: 'fr';

    if ($this->isEmpty($apiKey) || $this->isEmpty($model) || $this->isEmpty($voice) || $this->isEmpty($content)) {
      header('Content-Type: application/json');
      echo json_encode(array(
        'response' => array(
          'data' => 'missing config',
          'error' => 'configuration'
        ),
        'status' => 200
      ));
      return;
    }

    $taskUuid = $this->generateUuid();

    $payload = json_encode([
      [
        'taskType' => 'audioInference',
        'taskUUID' => $taskUuid,
        'model' => $model,
        'outputFormat' => $outputFormat,
        'speech' => [
          'text' => $content,
          'voice' => $voice,
          'language' => $language,
        ],
      ],
    ]);

    $ch = curl_init('https://api.runware.ai/v1');
    curl_setopt_array($ch, [
      CURLOPT_POST => true,
      CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $apiKey,
      ],
      CURLOPT_POSTFIELDS => $payload,
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_TIMEOUT => 180,
    ]);

    $raw = curl_exec($ch);
    $statusCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = $raw === false ? curl_error($ch) : null;
    curl_close($ch);

    $audioURL = null;
    if ($raw !== false && $statusCode >= 200 && $statusCode < 300) {
      $decoded = json_decode($raw, true);
      $data = $decoded['data'] ?? $decoded;
      if (is_array($data) && isset($data[0])) {
        $audioURL = $data[0]['audioURL'] ?? null;
      } elseif (is_array($data) && isset($data['audioURL'])) {
        $audioURL = $data['audioURL'];
      }
    }

    if ($audioURL === null || $audioURL === '') {
      $msg = $error ?: 'Runware audio request failed';
      $decoded = json_decode((string)$raw, true);
      if (is_array($decoded) && isset($decoded['errors'][0]['message'])) {
        $msg = $decoded['errors'][0]['message'];
      } elseif (is_array($decoded) && isset($decoded['error']['message'])) {
        $msg = $decoded['error']['message'];
      }
      header('Content-Type: application/json', true, $statusCode ?: 500);
      echo json_encode(array(
        'response' => array(
          'data' => '',
          'error' => $msg,
        ),
        'status' => $statusCode ?: 500,
      ));
      return;
    }

    // On transmet le flux audio généré à l'origine dans la réponse HTTP.
    $this->streamRemoteAudio($audioURL);
  }

  private function streamRemoteAudio($url)
  {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => false,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_WRITEFUNCTION => function ($curl, $data) {
        echo $data;
        if (function_exists('ob_flush')) {
          @ob_flush();
        }
        flush();
        return strlen($data);
      },
      CURLOPT_TIMEOUT => 180,
    ]);

    header('Content-Type: audio/mpeg');
    header('Cache-Control: no-cache');

    $result = curl_exec($ch);
    if ($result === false) {
      $error = curl_error($ch);
      // On ne peut plus renvoyer ni le body ni un autre statut ; on logs l'erreur.
      error_log('SummaryAndAudio: remote audio fetch failed - ' . $error);
    }
    curl_close($ch);
  }

  private function truncateChars($text, $maxLength)
  {
    if (function_exists('mb_substr')) {
      return mb_substr($text, 0, $maxLength);
    }
    return substr($text, 0, $maxLength);
  }

  private function generateUuid(): string
  {
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40); // version 4
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80); // variant RFC 4122
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
  }

  private function isEmpty($item)
  {
    return $item === null || trim($item) === '';
  }

  private function htmlToMarkdown($content)
  {
    if (!class_exists('DOMDocument') || !class_exists('DOMXPath')) {
      return trim(strip_tags($content));
    }

    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $content);
    libxml_clear_errors();

    $xpath = new DOMXPath($dom);

    $processNode = function ($node, $indentLevel = 0) use (&$processNode, $xpath) {
      $markdown = '';

      if ($node->nodeType === XML_TEXT_NODE) {
        $markdown .= trim($node->nodeValue);
      }

      if ($node->nodeType === XML_ELEMENT_NODE) {
        switch ($node->nodeName) {
          case 'p':
          case 'div':
            foreach ($node->childNodes as $child) {
              $markdown .= $processNode($child);
            }
            $markdown .= "\n\n";
            break;
          case 'h1':
            $markdown .= "# ";
            $markdown .= $processNode($node->firstChild);
            $markdown .= "\n\n";
            break;
          case 'h2':
            $markdown .= "## ";
            $markdown .= $processNode($node->firstChild);
            $markdown .= "\n\n";
            break;
          case 'h3':
            $markdown .= "### ";
            $markdown .= $processNode($node->firstChild);
            $markdown .= "\n\n";
            break;
          case 'h4':
            $markdown .= "#### ";
            $markdown .= $processNode($node->firstChild);
            $markdown .= "\n\n";
            break;
          case 'h5':
            $markdown .= "##### ";
            $markdown .= $processNode($node->firstChild);
            $markdown .= "\n\n";
            break;
          case 'h6':
            $markdown .= "###### ";
            $markdown .= $processNode($node->firstChild);
            $markdown .= "\n\n";
            break;
          case 'a':
            $markdown .= "`";
            $markdown .= $processNode($node->firstChild);
            $markdown .= "`";
            break;
          case 'img':
            $alt = $node->getAttribute('alt');
            $markdown .= "img: `" . $alt . "`";
            break;
          case 'strong':
          case 'b':
            $markdown .= "**";
            $markdown .= $processNode($node->firstChild);
            $markdown .= "**";
            break;
          case 'em':
          case 'i':
            $markdown .= "*";
            $markdown .= $processNode($node->firstChild);
            $markdown .= "*";
            break;
          case 'ul':
          case 'ol':
            $markdown .= "\n";
            foreach ($node->childNodes as $child) {
              if ($child->nodeName === 'li') {
                $markdown .= str_repeat("  ", $indentLevel) . "- ";
                $markdown .= $processNode($child, $indentLevel + 1);
                $markdown .= "\n";
              }
            }
            $markdown .= "\n";
            break;
          case 'li':
            $markdown .= str_repeat("  ", $indentLevel) . "- ";
            foreach ($node->childNodes as $child) {
              $markdown .= $processNode($child, $indentLevel + 1);
            }
            $markdown .= "\n";
            break;
          case 'br':
            $markdown .= "\n";
            break;
          case 'audio':
          case 'video':
            $alt = $node->getAttribute('alt');
            $markdown .= "[" . ($alt ? $alt : 'Media') . "]";
            break;
          default:
            foreach ($node->childNodes as $child) {
              $markdown .= $processNode($child);
            }
            break;
        }
      }

      return $markdown;
    };

    $nodes = $xpath->query('//body/*');

    $markdown = '';
    foreach ($nodes as $node) {
      $markdown .= $processNode($node);
    }

    $markdown = preg_replace('/(\n){3,}/', "\n\n", $markdown);

    return $markdown;
  }
}
