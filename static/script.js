// Surligne le paragraphe en cours de lecture (priorité absolue),
// sinon celui en cours de chargement. Les autres paragraphes ne sont pas surlignés.
function recomputeHighlight(container) {
  const article = container.querySelector('.oai-summary-article');
  if (!article) return;
  article.querySelectorAll('p.oai-para-playing, p.oai-para-loading').forEach(p => {
    p.classList.remove('oai-para-playing', 'oai-para-loading');
  });
  const playingBtn = container.querySelector('.oai-tts-paragraph.oai-playing');
  if (playingBtn) {
    const p = playingBtn.closest('p');
    if (p) p.classList.add('oai-para-playing');
    return;
  }
  const loadingBtn = container.querySelector('.oai-tts-paragraph.oai-loading');
  if (loadingBtn) {
    const p = loadingBtn.closest('p');
    if (p) p.classList.add('oai-para-loading');
  }
}

if (document.readyState && document.readyState !== 'loading') {
  configureSummarizeButtons();
} else {
  document.addEventListener('DOMContentLoaded', configureSummarizeButtons, false);
}

function configureSummarizeButtons() {
  document.getElementById('global').addEventListener('click', function (e) {
    for (var target = e.target; target && target != this; target = target.parentNode) {
      if (target.matches('.oai-summary-btn')) {
        e.preventDefault();
        e.stopPropagation();
        if (target.dataset.request) {
          summarizeButtonClick(target);
        }
        break;
      }
      if (target.matches('.oai-summary-read-btn')) {
        e.preventDefault();
        e.stopPropagation();
        if (target.dataset.request) {
          summaryReadButtonClick(target);
        }
        break;
      }
      if (target.matches('.oai-tts-btn')) {
        e.preventDefault();
        e.stopPropagation();
        if (target.dataset.request) {
          ttsButtonClick(target);
        }
        break;
      }
    }
  }, false);
}

// Arrête la lecture du résumé en cours (quand une nouvelle requête ou un reset commence)
function stopSummaryRead(container) {
  const btn = container.querySelector('.oai-summary-read-btn');
  if (!btn || !btn._summaryAudio) return;
  btn._summaryAudio.pause();
  btn._summaryAudio.src = '';
  btn._summaryAudio = null;
  btn.classList.remove('oai-playing');
  btn.setAttribute('aria-label', container.dataset.read);
  btn.setAttribute('title', container.dataset.read);
}

// Arrête la lecture de l'article en cours (séquentielle)
function stopArticlePlayback(container) {
  container.querySelectorAll('.oai-tts-paragraph').forEach((btn) => {
    if (btn._audio) {
      btn._audio.pause();
      btn._audio.src = '';
      btn._audio = null;
    }
    btn._sequenceParent = null;
    btn.classList.remove('oai-loading');
    btn.classList.remove('oai-playing');
    btn.setAttribute('aria-label', container.dataset.read);
    btn.setAttribute('title', container.dataset.read);
  });
  const articleBtn = container.querySelector('.oai-tts-btn:not(.oai-tts-paragraph)');
  if (articleBtn) {
    articleBtn._sequence = null;
    articleBtn._playNextParagraph = null;
    articleBtn.classList.remove('oai-playing');
    articleBtn.setAttribute('aria-label', container.dataset.read);
    articleBtn.setAttribute('title', container.dataset.read);
  }
  const article = container.querySelector('.oai-summary-article');
  if (article) {
    article.querySelectorAll('p.oai-para-playing, p.oai-para-loading').forEach((p) => {
      p.classList.remove('oai-para-playing', 'oai-para-loading');
    });
  }
}

function setOaiState(container, statusType, statusMsg, summaryText) {
  const button = container.querySelector('.oai-summary-btn');
  const moreButton = container.querySelector('.oai-summary-more');
  const content = container.querySelector('.oai-summary-content');
  const log = container.querySelector('.oai-summary-log');
  const readBtn = container.querySelector('.oai-summary-read-btn');
  if (statusMsg !== null) {
    if (statusMsg === 'finish') {
      log.textContent = '';
      log.style.display = 'none';
    } else {
      log.textContent = statusMsg;
      log.style.display = 'block';
    }
  }
  if (statusType === 1) {
    stopSummaryRead(container);
    container.classList.add('oai-loading');
    container.classList.remove('oai-error');
    button.disabled = true;
    content.innerHTML = '';
    if (readBtn) readBtn.style.display = 'none';
    if (moreButton) moreButton.style.display = 'none';
  } else if (statusType === 2) {
    stopSummaryRead(container);
    container.classList.remove('oai-loading');
    container.classList.add('oai-error');
    button.disabled = false;
    content.innerHTML = '';
    if (readBtn) readBtn.style.display = 'none';
    if (moreButton) moreButton.style.display = 'none';
  } else {
    container.classList.remove('oai-loading');
    container.classList.remove('oai-error');
    if (statusMsg === 'finish') {
      button.disabled = false;
      if (container.dataset.moreUsed) {
        if (moreButton) {
          moreButton.remove();
        }
        delete container.dataset.moreUsed;
      } else if (moreButton) {
        moreButton.style.display = 'inline-block';
      }
    }
  }

  if (summaryText) {
    content.innerHTML = summaryText;
  }
  // Afficher le bouton lecture seulement quand il y a un résumé à lire
  if (readBtn) {
    readBtn.style.display = content.textContent.trim() ? '' : 'none';
  }
}

async function summarizeButtonClick(target) {
  var container = target.closest('.oai-summary-wrap');
  var t = container.dataset;
  if (container.classList.contains('oai-loading')) {
    return;
  }

  if (target.classList.contains('oai-summary-more')) {
    container.dataset.moreUsed = '1';
  }

  container.classList.add('oai-summary-active');

  setOaiState(container, 1, t.preparingRequest, null);

  var url = target.dataset.request;
  var data = new URLSearchParams();
  data.append('ajax', 'true');
  data.append('_csrf', context.csrf);

  try {
    const response = await fetch(url, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded'
      },
      body: data
    });

    const contentType = (response.headers.get('Content-Type') || '').toLowerCase();
    // Mode standard : réponse JSON complète (ex. Synthetic) au lieu d'un flux SSE.
    const isJson = contentType.indexOf('application/json') !== -1;

    if (!response.ok && !isJson) {
      throw new Error(t.requestFailed + ' (1)');
    }

    const provider = response.headers.get('X-Summary-Provider') || 'openai';
    const pendingText = provider === 'ollama' ? t.pendingOllama : provider === 'synthetic' ? t.pendingSynthetic : t.pendingOpenai;
    setOaiState(container, 1, pendingText, null);

    if (isJson) {
      await readSummaryJson(container, response, t);
      return;
    }

    await streamSummary(container, response, provider);
  } catch (error) {
    console.error(error);
    setOaiState(container, 2, t.requestFailed + ' (2)', null);
  }
}

// Réponse JSON complète (mode standard) : le résumé est affiché d'un bloc.
async function readSummaryJson(container, response, t) {
  let data;
  try {
    data = await response.json();
  } catch (error) {
    console.error(error);
    setOaiState(container, 2, t.requestFailed + ' (5)', null);
    return;
  }

  const payload = data && data.response ? data.response : null;
  const errorMessage = payload && payload.error ? String(payload.error) : '';
  if (errorMessage) {
    setOaiState(
      container,
      2,
      errorMessage === 'configuration' ? (t.missingConfig || errorMessage) : errorMessage,
      null
    );
    return;
  }

  const text = payload && typeof payload.data === 'string' ? payload.data : '';
  if (!text.trim()) {
    setOaiState(container, 2, t.requestFailed + ' (5)', null);
    return;
  }

  setOaiState(container, 0, 'finish', marked.parse(text));
}

async function streamSummary(container, response, provider) {
  const t = container.dataset;
  try {
    setOaiState(container, 1, t.receivingAnswer, null);
    const reader = response.body.getReader();
    const decoder = new TextDecoder('utf-8');
    let text = '';
    let buffer = '';
    if (provider === 'ollama') {
      while (true) {
        const { done, value } = await reader.read();
        if (done) {
          setOaiState(container, 0, 'finish', null);
          break;
        }
        buffer += decoder.decode(value, { stream: true });
        let endIndex;
        while ((endIndex = buffer.indexOf('\n')) !== -1) {
          const jsonString = buffer.slice(0, endIndex).trim();
          buffer = buffer.slice(endIndex + 1);
          if (!jsonString) continue;
          try {
            const json = JSON.parse(jsonString);
            if (json.response) {
              text += json.response;
              setOaiState(container, 0, null, marked.parse(text));
            }
          } catch (e) {
            console.error('Error parsing JSON:', e, 'Chunk:', jsonString);
          }
        }
      }
    } else if (provider === 'synthetic') {
      // Format SSE OpenAI chat completions : choices[0].delta.content
      while (true) {
        const { done, value } = await reader.read();
        if (done) {
          setOaiState(container, 0, 'finish', null);
          break;
        }
        buffer += decoder.decode(value, { stream: true });
        const parts = buffer.split(/\n\n/);
        buffer = parts.pop();
        for (const part of parts) {
          const lines = part.trim().split('\n');
          const dataLine = lines.find(l => l.startsWith('data:'));
          if (!dataLine) continue;
          const data = dataLine.slice(5).trim();
          if (data === '[DONE]') {
            setOaiState(container, 0, 'finish', null);
            return;
          }
          try {
            const json = JSON.parse(data);
            const delta = json.choices && json.choices[0] && json.choices[0].delta && json.choices[0].delta.content;
            if (delta) {
              text += delta;
              setOaiState(container, 0, null, marked.parse(text));
            }
          } catch (e) {
            console.error('Error parsing JSON:', e, 'Chunk:', data);
          }
        }
      }
    } else {
      while (true) {
        const { done, value } = await reader.read();
        if (done) {
          if (buffer.trim()) {
            try {
              const json = JSON.parse(buffer.trim());
              if (json.output_text) {
                text += json.output_text;
                setOaiState(container, 0, null, marked.parse(text));
              }
            } catch (e) {
              console.error('Error parsing final JSON:', e, 'Chunk:', buffer);
              setOaiState(container, 2, t.requestFailed + ' (3)', null);
            }
          }
          setOaiState(container, 0, 'finish', null);
          break;
        }
        buffer += decoder.decode(value, { stream: true });
        let parts = buffer.split(/\n\n/);
        buffer = parts.pop();
        for (let part of parts) {
          const lines = part.trim().split('\n');
          const dataLine = lines.find(l => l.startsWith('data:'));
          if (!dataLine) continue;
          let data = dataLine.slice(5).trim();
          if (data === '[DONE]') {
            setOaiState(container, 0, 'finish', null);
            return;
          }
          try {
            const json = JSON.parse(data);
            if (json.type === 'response.completed') {
              setOaiState(container, 0, 'finish', null);
              return;
            }
            const delta = json.delta || json.output_text || '';
            if (delta) {
              text += delta;
              setOaiState(container, 0, null, marked.parse(text));
            }
          } catch (e) {
            console.error('Error parsing JSON:', e, 'Chunk:', data);
          }
        }
      }
    }
  } catch (error) {
    console.error(error);
    setOaiState(container, 2, t.requestFailed + ' (4)', null);
  }
}

async function summaryReadButtonClick(target) {
  const container = target.closest('.oai-summary-wrap');
  stopArticlePlayback(container);
  const log = container.querySelector('.oai-summary-log');
  const t = container.dataset;
  const readLabel = t.read;
  const pauseLabel = t.pause;
  const msgPrepAudio = t.preparingAudio;
  const msgAudioFailed = t.audioFailed;

  const content = container.querySelector('.oai-summary-content');
  const text = content ? content.textContent.trim() : '';

  if (target._summaryAudio) {
    if (target._summaryAudio.paused) {
      try {
        await target._summaryAudio.play();
        target.classList.add('oai-playing');
        target.setAttribute('aria-label', pauseLabel);
        target.setAttribute('title', pauseLabel);
        log.textContent = '';
        log.style.display = 'none';
      } catch (err) {
        console.error('Playback failed', err);
        log.textContent = msgAudioFailed;
        log.style.display = 'block';
        target.classList.remove('oai-playing');
        target.setAttribute('aria-label', readLabel);
        target.setAttribute('title', readLabel);
      }
    } else {
      target._summaryAudio.pause();
      target.classList.remove('oai-playing');
      target.setAttribute('aria-label', readLabel);
      target.setAttribute('title', readLabel);
    }
    return;
  }

  if (!text) return;

  target.disabled = true;
  log.textContent = msgPrepAudio;
  log.style.display = 'block';

  try {
    const url = target.dataset.request;
    const form = new URLSearchParams();
    form.append('ajax', 'true');
    form.append('_csrf', context.csrf);
    form.append('content', text);

    const testAudio = document.createElement('audio');
    let responseFormat = 'opus';
    if (!testAudio.canPlayType('audio/ogg; codecs=opus')) {
      if (testAudio.canPlayType('audio/mpeg')) {
        responseFormat = 'mp3';
      } else if (testAudio.canPlayType('audio/ogg')) {
        responseFormat = 'ogg';
      }
    }
    form.append('format', responseFormat);

    const audio = document.createElement('audio');
    const qs = url.includes('?') ? '&' : '?';
    audio.src = url + qs + form.toString();
    audio.preload = 'auto';
    audio.load();
    target._summaryAudio = audio;

    audio.addEventListener('ended', () => {
      target.classList.remove('oai-playing');
      target.setAttribute('aria-label', readLabel);
      target.setAttribute('title', readLabel);
      target._summaryAudio = null;
      log.textContent = '';
      log.style.display = 'none';
    });
    audio.addEventListener('error', () => {
      log.textContent = msgAudioFailed;
      log.style.display = 'block';
      target.classList.remove('oai-playing');
      target.setAttribute('aria-label', readLabel);
      target.setAttribute('title', readLabel);
      target._summaryAudio = null;
    }, { once: true });

    await audio.play();
    target.classList.add('oai-playing');
    target.setAttribute('aria-label', pauseLabel);
    target.setAttribute('title', pauseLabel);
    log.textContent = '';
    log.style.display = 'none';
  } catch (err) {
    console.error(err);
    log.textContent = msgAudioFailed;
    log.style.display = 'block';
  } finally {
    target.disabled = false;
  }
}

async function ttsButtonClick(target, forceStop = false, preload = false) {
  const container = target.closest('.oai-summary-wrap');
  const log = container.querySelector('.oai-summary-log');
  const t = container.dataset;
  const readLabel = t.read;
  const pauseLabel = t.pause;
  const msgPrepAudio = t.preparingAudio;
  const msgAudioFailed = t.audioFailed;
  const msgRequestFailed = t.requestFailed;

  const maybePreloadNext = (btn) => {
    const parent = btn._sequenceParent;
    if (!parent || !parent._sequence) return;
    const seq = parent._sequence;
    const nextBtn = seq.buttons[seq.index];
    if (nextBtn && !nextBtn._audio) {
      ttsButtonClick(nextBtn, false, true);
    }
  };

  // Global article button: handle sequential paragraph reading
  if (!target.classList.contains('oai-tts-paragraph')) {
    if (target._sequence) {
      const currentBtn = target._sequence.currentBtn;
      if (currentBtn) {
        await ttsButtonClick(currentBtn);
        if (currentBtn._audio && !currentBtn._audio.paused) {
          target.classList.add('oai-playing');
          target.setAttribute('aria-label', pauseLabel);
          target.setAttribute('title', pauseLabel);
        } else {
          target.classList.remove('oai-playing');
          target.setAttribute('aria-label', readLabel);
          target.setAttribute('title', readLabel);
        }
      }
      recomputeHighlight(container);
      return;
    }

    const buttons = Array.from(container.querySelectorAll('.oai-tts-paragraph'));
    if (buttons.length === 0) {
      return;
    }
    target._sequence = { buttons: buttons, index: 0, currentBtn: null };
    target.classList.add('oai-playing');
    target.setAttribute('aria-label', pauseLabel);
    target.setAttribute('title', pauseLabel);
    target._playNextParagraph = function () {
      const seq = target._sequence;
      if (!seq || seq.index >= seq.buttons.length) {
        target.classList.remove('oai-playing');
        target.setAttribute('aria-label', readLabel);
        target.setAttribute('title', readLabel);
        target._sequence = null;
        log.textContent = '';
        log.style.display = 'none';
        return;
      }
      const btn = seq.buttons[seq.index++];
      seq.currentBtn = btn;
      btn._sequenceParent = target;
      ttsButtonClick(btn);
    };
    target._playNextParagraph();
    return;
  }

  // Paragraph button: start sequence from this paragraph
  const articleBtn = container.querySelector('.oai-tts-btn:not(.oai-tts-paragraph)');
  if (articleBtn && !target._sequenceParent && !preload) {
    if (
      articleBtn._sequence &&
      articleBtn._sequence.currentBtn &&
      articleBtn._sequence.currentBtn !== target
    ) {
      await ttsButtonClick(articleBtn._sequence.currentBtn, true);
    }
    const buttons = Array.from(container.querySelectorAll('.oai-tts-paragraph'));
    articleBtn._sequence = {
      buttons: buttons,
      index: buttons.indexOf(target) + 1,
      currentBtn: target
    };
    articleBtn.classList.add('oai-playing');
    articleBtn.setAttribute('aria-label', pauseLabel);
    articleBtn.setAttribute('title', pauseLabel);
    articleBtn._playNextParagraph = function () {
      const seq = articleBtn._sequence;
      if (!seq || seq.index >= seq.buttons.length) {
        articleBtn.classList.remove('oai-playing');
        articleBtn.setAttribute('aria-label', readLabel);
        articleBtn.setAttribute('title', readLabel);
        articleBtn._sequence = null;
        log.textContent = '';
        log.style.display = 'none';
        return;
      }
      const btn = seq.buttons[seq.index++];
      seq.currentBtn = btn;
      btn._sequenceParent = articleBtn;
      ttsButtonClick(btn);
    };
    target._sequenceParent = articleBtn;
  }

  // Toggle play/pause or cancel if audio already loaded for paragraph button
  if (target._audio) {
    if (preload) {
      return;
    }
    if (forceStop) {
      target._audio.pause();
      target._audio.src = '';
      target._audio = null;
      log.textContent = '';
      log.style.display = 'none';
      target.classList.remove('oai-loading');
      target.classList.remove('oai-playing');
      target.setAttribute('aria-label', readLabel);
      target.setAttribute('title', readLabel);
      if (target._sequenceParent) {
        const parent = target._sequenceParent;
        target._sequenceParent = null;
        parent.classList.remove('oai-playing');
        parent.setAttribute('aria-label', readLabel);
        parent.setAttribute('title', readLabel);
        parent._sequence = null;
      }
      recomputeHighlight(container);
      return;
    }

    if (target.classList.contains('oai-loading')) {
      // Le paragraphe est encore en chargement : pas de basculement manuel.
      return;
    }

    if (target._audio.paused) {
      try {
        await target._audio.play();
        target.classList.remove('oai-loading');
        target.classList.add('oai-playing');
        target.setAttribute('aria-label', pauseLabel);
        target.setAttribute('title', pauseLabel);
        log.textContent = '';
        log.style.display = 'none';
        recomputeHighlight(container);
        maybePreloadNext(target);
      } catch (err) {
        console.error('Playback failed', err);
        log.textContent = msgAudioFailed;
        log.style.display = 'block';
        target.classList.remove('oai-loading');
        target.classList.remove('oai-playing');
        target.setAttribute('aria-label', readLabel);
        target.setAttribute('title', readLabel);
        recomputeHighlight(container);
        target._audio.addEventListener(
          'canplay',
          async () => {
            try {
              await target._audio.play();
              target.classList.remove('oai-loading');
              target.classList.add('oai-playing');
              target.setAttribute('aria-label', pauseLabel);
              target.setAttribute('title', pauseLabel);
              log.textContent = '';
              log.style.display = 'none';
              recomputeHighlight(container);
              maybePreloadNext(target);
            } catch (err2) {
              console.error('Playback retry failed', err2);
            }
          },
          { once: true }
        );
        return;
      }
    } else {
      target._audio.pause();
      target.classList.remove('oai-loading');
      target.classList.remove('oai-playing');
      target.setAttribute('aria-label', readLabel);
      target.setAttribute('title', readLabel);
      recomputeHighlight(container);
    }
    if (target._sequenceParent) {
      const parent = target._sequenceParent;
      if (target._audio && !target._audio.paused) {
        parent.classList.add('oai-playing');
        parent.setAttribute('aria-label', pauseLabel);
        parent.setAttribute('title', pauseLabel);
      } else {
        parent.classList.remove('oai-playing');
        parent.setAttribute('aria-label', readLabel);
        parent.setAttribute('title', readLabel);
        if (!target._audio) {
          parent._sequence = null;
        }
      }
    }
    recomputeHighlight(container);
    return;
  }

  let text;
  if (target.classList.contains('oai-tts-paragraph')) {
    const p = target.closest('p');
    text = p ? p.textContent.trim() : '';
  } else {
    const article = container.querySelector('.oai-summary-article');
    text = article ? article.textContent.trim() : '';
  }
  if (!text) {
    return;
  }

  const url = target.dataset.request;
  const form = new URLSearchParams();
  form.append('ajax', 'true');
  form.append('_csrf', context.csrf);
  form.append('content', text);

  const testAudio = document.createElement('audio');
  let responseFormat = 'opus';
  if (!testAudio.canPlayType('audio/ogg; codecs=opus')) {
    if (testAudio.canPlayType('audio/mpeg')) {
      responseFormat = 'mp3';
    } else if (testAudio.canPlayType('audio/ogg')) {
      responseFormat = 'ogg';
    }
  }
  form.append('format', responseFormat);

  if (!preload) {
    target.disabled = true;
    log.textContent = msgPrepAudio;
    log.style.display = 'block';
  }
  target.classList.add('oai-loading');
  recomputeHighlight(container);
  try {
    const audio = target._audio || document.createElement('audio');
    if (!target._audio) {
      const qs = url.includes('?') ? '&' : '?';
      const audioUrl = url + qs + form.toString();
      audio.src = audioUrl;
      audio.preload = 'auto';
      audio.load();
      audio.addEventListener('canplay', () => {
        target.classList.remove('oai-loading');
        recomputeHighlight(container);
      });
      audio.addEventListener('ended', () => {
        target.classList.remove('oai-loading');
        target.classList.remove('oai-playing');
        target.setAttribute('aria-label', readLabel);
        target.setAttribute('title', readLabel);
        recomputeHighlight(container);
        if (target._sequenceParent) {
          const parent = target._sequenceParent;
          target._sequenceParent = null;
          parent._playNextParagraph();
        }
      });
      audio.addEventListener(
        'error',
        () => {
          log.textContent = msgAudioFailed;
          log.style.display = 'block';
          target.classList.remove('oai-loading');
          target.classList.remove('oai-playing');
          target.setAttribute('aria-label', readLabel);
          target.setAttribute('title', readLabel);
          recomputeHighlight(container);
          if (target._sequenceParent) {
            const parent = target._sequenceParent;
            target._sequenceParent = null;
            parent._playNextParagraph();
          }
        },
        { once: true }
      );
    }
    target._audio = audio;

    if (!preload) {
      try {
        await audio.play();
        target.classList.remove('oai-loading');
        target.classList.add('oai-playing');
        target.setAttribute('aria-label', pauseLabel);
        target.setAttribute('title', pauseLabel);
        log.textContent = '';
        log.style.display = 'none';
        recomputeHighlight(container);
        maybePreloadNext(target);
      } catch (err) {
        console.error('Playback failed', err);
        log.textContent = msgAudioFailed;
        log.style.display = 'block';
        target.classList.remove('oai-loading');
        target.classList.remove('oai-playing');
        target.setAttribute('aria-label', readLabel);
        target.setAttribute('title', readLabel);
        recomputeHighlight(container);
      }
    }
  } catch (err) {
    console.error(err);
    if (!preload) {
      log.textContent = msgAudioFailed;
      log.style.display = 'block';
    }
    target._audio = null;
    target.classList.remove('oai-loading');
    target.classList.remove('oai-playing');
    recomputeHighlight(container);
  } finally {
    if (!preload) {
      target.disabled = false;
    }
  }
}

