/**
 * GO - Media Renderer
 * Deferred video loading (single network fetch, IntersectionObserver for autoplay)
 * and accessible custom video controls.
 */

let goVideoObserver = null;

/**
 * Returns a shared IntersectionObserver for autoplay videos (loads near viewport,
 * pauses when scrolled out of view, resumes when scrolling back).
 *
 * @returns {IntersectionObserver|null}
 */
function get_video_observer() {
  if (!('IntersectionObserver' in window)) {
    return null;
  }

  if (!goVideoObserver) {
    goVideoObserver = new IntersectionObserver(
      (entries) => {
        entries.forEach((entry) => {
          const wrapper = entry.target;
          const video = wrapper.querySelector('.vid-wrap__video');
          if (!video) return;

          wrapper.dataset.goInView = entry.isIntersecting ? '1' : '0';

          if (entry.isIntersecting) {
            if (video.dataset.goLoaded !== '1') {
              load_deferred_video(video, wrapper, true);
            } else if (
              video.dataset.goAutoPaused === '1' &&
              video.dataset.goUserPaused !== '1'
            ) {
              delete video.dataset.goAutoPaused;
              video.play().catch(() => {});
            }
          } else if (
            video.dataset.goLoaded === '1' &&
            !video.paused &&
            !video.ended
          ) {
            video.dataset.goAutoPaused = '1';
            video.pause();
          }
        });
      },
      { rootMargin: '250px 0px' }
    );
  }

  return goVideoObserver;
}

/**
 * Initializes deferred video loading for all .vid-wrap elements on the page.
 */
function init_defer_video() {
  const videoWrappers = document.querySelectorAll('.vid-wrap');
  if (!videoWrappers.length) return;

  const observer = get_video_observer();

  videoWrappers.forEach((wrapper) => {
    if (wrapper.dataset.goInitialized === '1') return;
    wrapper.dataset.goInitialized = '1';

    const video = wrapper.querySelector('.vid-wrap__video');
    if (!video) return;

    if (video.hasAttribute('autoplay')) {
      if (observer) {
        observer.observe(wrapper);
      } else {
        wrapper.dataset.goInView = '1';
        load_deferred_video(video, wrapper, true);
      }
    } else {
      const onFirstInteraction = () => {
        wrapper.classList.remove('vid-wrap--unTouched');
        load_deferred_video(video, wrapper, true);
      };

      wrapper.addEventListener('click', onFirstInteraction, { once: true });
    }
  });
}

/**
 * Activates custom video controls for a given video wrapper (idempotent, null-safe).
 *
 * @param {HTMLElement} videoWrapper
 */
function activate_video_controls(videoWrapper) {
  if (!videoWrapper || videoWrapper.dataset.goControlsInit === '1') return;

  const videoControls = videoWrapper.querySelector('.vid-wrap__controls');
  const video = videoWrapper.querySelector('.vid-wrap__video');
  if (!videoControls || !video) return;

  videoWrapper.dataset.goControlsInit = '1';

  const playpause = videoControls.querySelector('.vid-wrap__controls__playpause');
  const stop = videoControls.querySelector('.vid-wrap__controls__stop');
  const mute = videoControls.querySelector('.vid-wrap__controls__mute');
  const progressContainer = videoControls.querySelector('.vid-wrap__controls__progress');
  const progressInput = videoControls.querySelector('.vid-wrap__controls__progress-input');
  const legacyProgressBar = videoControls.querySelector('.vid-wrap__controls__progress progress');
  const fullscreen = videoControls.querySelector('.vid-wrap__controls__fs');

  let isSeeking = false;

  function updateProgressUI(percent) {
    const clamped = Math.min(100, Math.max(0, Number.isFinite(percent) ? percent : 0));
    if (progressInput) {
      progressInput.value = clamped.toFixed(1);
      progressInput.style.setProperty('--go-progress', `${clamped}%`);
    } else if (legacyProgressBar) {
      legacyProgressBar.value = clamped / 100;
    }
  }

  function changeButtonState(type) {
    if (type === 'playpause') {
      if (!playpause) return;
      const isPlaying = !video.paused && !video.ended;
      playpause.dataset.state = isPlaying ? 'pause' : 'play';
      playpause.setAttribute('aria-pressed', isPlaying ? 'true' : 'false');
      const label = isPlaying ? playpause.dataset.labelPause : playpause.dataset.labelPlay;
      if (label) {
        playpause.setAttribute('aria-label', label);
      }
      videoWrapper.classList.toggle('vid-wrap--playing', isPlaying);
    } else if (type === 'mute') {
      if (!mute) return;
      const isMuted = Boolean(video.muted);
      mute.dataset.state = isMuted ? 'unmute' : 'mute';
      mute.setAttribute('aria-pressed', isMuted ? 'true' : 'false');
      const label = isMuted ? mute.dataset.labelUnmute : mute.dataset.labelMute;
      if (label) {
        mute.setAttribute('aria-label', label);
      }
    } else if (type === 'fullscreen') {
      if (!fullscreen) return;
      const isFs =
        document.fullscreenElement === video ||
        document.fullscreenElement === videoWrapper;
      fullscreen.dataset.state = isFs ? 'cancel-fullscreen' : 'go-fullscreen';
      const label = isFs ? fullscreen.dataset.labelExit : fullscreen.dataset.labelEnter;
      if (label) {
        fullscreen.setAttribute('aria-label', label);
      }
    }
  }

  if (playpause) {
    playpause.addEventListener('click', () => {
      videoWrapper.classList.remove('vid-wrap--unTouched');
      if (video.paused || video.ended) {
        delete video.dataset.goUserPaused;
        delete video.dataset.goAutoPaused;
        video.play().catch(() => {});
      } else {
        video.dataset.goUserPaused = '1';
        delete video.dataset.goAutoPaused;
        video.pause();
      }
    });
  }

  if (stop) {
    stop.addEventListener('click', () => {
      videoWrapper.classList.remove('vid-wrap--unTouched');
      video.dataset.goUserPaused = '1';
      delete video.dataset.goAutoPaused;
      video.pause();
      video.currentTime = 0;
      updateProgressUI(0);
    });
  }

  if (mute) {
    mute.addEventListener('click', () => {
      videoWrapper.classList.remove('vid-wrap--unTouched');
      video.muted = !video.muted;
      changeButtonState('mute');
    });
  }

  if (progressInput) {
    progressInput.addEventListener('pointerdown', () => {
      isSeeking = true;
    });
    progressInput.addEventListener('pointerup', () => {
      isSeeking = false;
    });
    progressInput.addEventListener('pointercancel', () => {
      isSeeking = false;
    });

    progressInput.addEventListener('input', () => {
      videoWrapper.classList.remove('vid-wrap--unTouched');
      const pct = Math.min(100, Math.max(0, parseFloat(progressInput.value) || 0));
      progressInput.style.setProperty('--go-progress', `${pct}%`);
      if (Number.isFinite(video.duration) && video.duration > 0) {
        video.currentTime = (pct / 100) * video.duration;
      }
    });
  } else if (progressContainer && legacyProgressBar) {
    if (!('max' in legacyProgressBar)) {
      progressContainer.dataset.state = 'fake';
    }
    progressContainer.addEventListener('click', (e) => {
      videoWrapper.classList.remove('vid-wrap--unTouched');
      const rect = progressContainer.getBoundingClientRect();
      if (rect.width <= 0) return;
      const pos = Math.min(1, Math.max(0, (e.clientX - rect.left) / rect.width));
      if (Number.isFinite(video.duration) && video.duration > 0) {
        video.currentTime = pos * video.duration;
      }
    });
  }

  if (fullscreen) {
    fullscreen.addEventListener('click', () => {
      videoWrapper.classList.remove('vid-wrap--unTouched');
      if (document.fullscreenElement) {
        document.exitFullscreen().catch(() => {});
      } else if (video.requestFullscreen) {
        video.requestFullscreen().catch(() => {});
      } else if (typeof video.webkitEnterFullscreen === 'function') {
        video.webkitEnterFullscreen();
      }
    });

    document.addEventListener('fullscreenchange', () => changeButtonState('fullscreen'));
  }

  video.addEventListener('timeupdate', () => {
    if (Number.isFinite(video.duration) && video.duration > 0) {
      videoWrapper.classList.remove('vid-wrap--progress-loading');
      if (!isSeeking) {
        updateProgressUI((video.currentTime / video.duration) * 100);
      }
    }
  });

  video.addEventListener('play', () => changeButtonState('playpause'));
  video.addEventListener('pause', () => changeButtonState('playpause'));
  video.addEventListener('ended', () => changeButtonState('playpause'));
  video.addEventListener('loadedmetadata', () => changeButtonState('mute'));
  video.addEventListener('volumechange', () => changeButtonState('mute'));

  // Sync initial button states
  changeButtonState('playpause');
  changeButtonState('mute');
  changeButtonState('fullscreen');
}

/**
 * Loads the first matching deferred <source data-src> directly without duplicate fetch().
 *
 * @param {HTMLVideoElement} video
 * @param {HTMLElement} wrapper
 * @param {boolean} [playOnLoad=false]
 */
function load_deferred_video(video, wrapper, playOnLoad = false) {
  if (!video || video.dataset.goLoaded === '1') return;
  video.dataset.goLoaded = '1';

  const sources = video.querySelectorAll('source[data-src]');
  let matched = false;

  for (const source of sources) {
    const mq = source.getAttribute('media');
    if (!mq || window.matchMedia(mq).matches) {
      const url = source.getAttribute('data-src');
      if (url) {
        source.setAttribute('src', url);
        matched = true;
        break;
      }
    }
  }

  if (!matched && sources.length) {
    const fallbackUrl = sources[0].getAttribute('data-src');
    if (fallbackUrl) {
      sources[0].setAttribute('src', fallbackUrl);
      matched = true;
    }
  }

  if (!matched) return;

  video.addEventListener(
    'loadeddata',
    () => {
      wrapper.classList.remove('vid-wrap--loading', 'vid-wrap--progress-loading');
      activate_video_controls(wrapper);

      if (playOnLoad || video.hasAttribute('autoplay')) {
        if (video.hasAttribute('autoplay') && wrapper.dataset.goInView === '0') {
          video.dataset.goAutoPaused = '1';
          return;
        }
        video.play().catch(() => {});
      }
    },
    { once: true }
  );

  video.load();
}

// Backwards-compatible alias for any external caller
const defer_video = load_deferred_video;

function boot_go_media_renderer() {
  if (document.querySelector('.vid-wrap')) {
    init_defer_video();
  }
}

if (document.readyState !== 'loading') {
  boot_go_media_renderer();
} else {
  document.addEventListener('DOMContentLoaded', boot_go_media_renderer, { once: true });
}
