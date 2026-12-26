(function (Drupal, drupalSettings) {
  'use strict';

  var loaded = false;

  function loadStylesheet(href) {
    return new Promise(function (resolve, reject) {
      var link = document.createElement('link');
      link.rel = 'stylesheet';
      link.href = href;
      link.media = 'all';
      link.onload = resolve;
      link.onerror = reject;
      document.head.appendChild(link);
    });
  }

  function loadScript(src) {
    return new Promise(function (resolve, reject) {
      var script = document.createElement('script');
      script.src = src;
      script.onload = resolve;
      script.onerror = reject;
      document.body.appendChild(script);
    });
  }

  function loadWidget() {
    if (loaded) {
      return;
    }
    loaded = true;

    var settings = drupalSettings.googleReviewsCarousel || {};
    if (!settings.css || !settings.js) {
      return;
    }

    loadStylesheet(settings.css)
      .then(function () {
        return loadScript(settings.js);
      })
      .then(function () {
        Drupal.attachBehaviors(document, drupalSettings);
      })
      .catch(function () {
        loaded = false;
      });
  }

  function schedule() {
    if ('requestIdleCallback' in window) {
      window.requestIdleCallback(loadWidget, { timeout: 2500 });
    }
    else {
      window.setTimeout(loadWidget, 1200);
    }
  }

  Drupal.behaviors.googleReviewsCarouselLoader = {
    attach: function (context) {
      if (context !== document || loaded) {
        return;
      }

      var carousel = document.querySelector('.google-reviews-carousel');
      if (!carousel) {
        return;
      }

      if ('IntersectionObserver' in window) {
        var observer = new IntersectionObserver(function (entries) {
          if (entries.some(function (entry) { return entry.isIntersecting; })) {
            observer.disconnect();
            loadWidget();
          }
        }, { rootMargin: '240px 0px' });
        observer.observe(carousel);
      }

      if (document.readyState === 'complete') {
        schedule();
      }
      else {
        window.addEventListener('load', schedule, { once: true });
      }
    },
  };
})(Drupal, drupalSettings);
