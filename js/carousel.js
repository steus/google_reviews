(function (Drupal) {
  'use strict';

  function initExpandableTexts(root, onHeightChange) {
    const bodies = Array.from(root.querySelectorAll('.google-reviews-carousel__body'));

    bodies.forEach((body) => {
      const text = body.querySelector('.google-reviews-carousel__text');
      const toggle = body.querySelector('.google-reviews-carousel__toggle');
      if (!text || !toggle) {
        return;
      }

      const measureOverflow = () => {
        const wasExpanded = !text.classList.contains('is-clamped');
        if (wasExpanded) {
          text.classList.add('is-clamped');
        }
        const overflows = text.scrollHeight > text.clientHeight + 1;
        if (wasExpanded) {
          text.classList.remove('is-clamped');
        }
        toggle.hidden = !overflows && !wasExpanded;
        if (!overflows && wasExpanded) {
          collapseBody(body);
        }
        return overflows;
      };

      toggle.addEventListener('click', () => {
        const expanded = text.classList.contains('is-clamped') === false;
        if (expanded) {
          collapseBody(body);
        }
        else {
          expandBody(body);
        }
        if (typeof onHeightChange === 'function') {
          onHeightChange();
        }
      });

      measureOverflow();
      body._grMeasure = measureOverflow;
    });

    return {
      collapseAll() {
        bodies.forEach(collapseBody);
      },
      remeasure() {
        bodies.forEach((body) => {
          if (typeof body._grMeasure === 'function') {
            body._grMeasure();
          }
        });
      },
    };
  }

  function expandBody(body) {
    const text = body.querySelector('.google-reviews-carousel__text');
    const toggle = body.querySelector('.google-reviews-carousel__toggle');
    if (!text || !toggle) {
      return;
    }
    text.classList.remove('is-clamped');
    toggle.setAttribute('aria-expanded', 'true');
    toggle.textContent = toggle.getAttribute('data-label-less') || Drupal.t('Show less');
    toggle.hidden = false;
  }

  function collapseBody(body) {
    const text = body.querySelector('.google-reviews-carousel__text');
    const toggle = body.querySelector('.google-reviews-carousel__toggle');
    if (!text || !toggle) {
      return;
    }
    text.classList.add('is-clamped');
    toggle.setAttribute('aria-expanded', 'false');
    toggle.textContent = toggle.getAttribute('data-label-more') || Drupal.t('Show more');
  }

  function initCarousel(root) {
    const viewport = root.querySelector('.google-reviews-carousel__viewport');
    const track = root.querySelector('.google-reviews-carousel__track');
    const slides = Array.from(root.querySelectorAll('.google-reviews-carousel__slide'));
    const prevBtn = root.querySelector('.google-reviews-carousel__nav--prev');
    const nextBtn = root.querySelector('.google-reviews-carousel__nav--next');
    const dotsWrap = root.querySelector('.google-reviews-carousel__dots');
    if (!viewport || !track || !slides.length) {
      return;
    }

    let index = 0;
    let autoTimer = null;
    const delay = 6000;
    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const dots = [];

    function syncViewportHeight() {
      const active = slides[index];
      if (!active) {
        return;
      }
      viewport.style.height = active.offsetHeight + 'px';
    }

    const expandable = initExpandableTexts(root, () => {
      // Expanding pauses autoplay so the reader can finish.
      stopAuto();
      syncViewportHeight();
    });

    function update() {
      track.style.transform = 'translateX(-' + index * 100 + '%)';
      dots.forEach((dot, i) => {
        const active = i === index;
        dot.classList.toggle('active', active);
        dot.setAttribute('aria-current', active ? 'true' : 'false');
      });
      syncViewportHeight();
    }

    function goTo(i, user) {
      // Always collapse before moving so the next slide starts short.
      expandable.collapseAll();
      expandable.remeasure();
      index = (i + slides.length) % slides.length;
      update();
      if (user) {
        restartAuto();
      }
    }

    function startAuto() {
      if (reduceMotion || slides.length < 2) {
        return;
      }
      stopAuto();
      autoTimer = window.setInterval(() => goTo(index + 1), delay);
    }

    function stopAuto() {
      if (autoTimer) {
        window.clearInterval(autoTimer);
        autoTimer = null;
      }
    }

    function restartAuto() {
      stopAuto();
      startAuto();
    }

    if (slides.length > 1 && dotsWrap) {
      slides.forEach((_, i) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.setAttribute('aria-label', Drupal.t('Review @num of @total', {
          '@num': String(i + 1),
          '@total': String(slides.length),
        }));
        button.setAttribute('aria-current', i === 0 ? 'true' : 'false');
        button.addEventListener('click', () => goTo(i, true));
        dotsWrap.appendChild(button);
        dots.push(button);
      });
    }

    if (nextBtn) {
      nextBtn.addEventListener('click', () => goTo(index + 1, true));
    }
    if (prevBtn) {
      prevBtn.addEventListener('click', () => goTo(index - 1, true));
    }

    root.addEventListener('mouseenter', stopAuto);
    root.addEventListener('mouseleave', startAuto);
    root.addEventListener('focusin', stopAuto);
    root.addEventListener('focusout', startAuto);
    root.addEventListener('keydown', (event) => {
      if (slides.length < 2) {
        return;
      }
      if (event.key === 'ArrowRight') {
        event.preventDefault();
        goTo(index + 1, true);
      }
      else if (event.key === 'ArrowLeft') {
        event.preventDefault();
        goTo(index - 1, true);
      }
    });

    window.addEventListener('resize', () => {
      expandable.remeasure();
      syncViewportHeight();
    });

    update();
    startAuto();
    root.classList.add('is-ready');
  }

  Drupal.behaviors.googleReviewsCarousel = {
    attach(context) {
      const roots = once('google-reviews-carousel', '.google-reviews-carousel', context);
      roots.forEach(initCarousel);
    },
  };
})(Drupal);
