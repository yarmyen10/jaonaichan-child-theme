/**
 * Mobile menu panel: the hamburger shows the menu list, the magnifier opens a full-screen search with suggestions
 * (categories before typing, matching products and categories while typing).
 * Data: WooCommerce's public Store API. Submitting is the form's own: the shop's product search page.
 */
(function () {
  var popup = document.getElementById('ast-mobile-popup');
  var cfg = window.jnMenuSearch;
  if (!popup || !cfg || !window.fetch || !window.AbortController) return;
  var content = popup.querySelector('.ast-mobile-popup-content');
  var form = content && content.querySelector('form.search-form');
  if (!form) return;
  var input = form.querySelector('input[name="s"]');
  input.autocomplete = 'off';
  input.setAttribute('enterkeyhint', 'search');

  // the block of the panel that holds the search box = the ancestor whose siblings hold the menu
  var box = form;
  while (box.parentElement !== content && !box.parentElement.querySelector('.main-header-menu')) box = box.parentElement;

  var out = el('div', 'jn-ms');
  out.setAttribute('aria-live', 'polite');
  // which parts each mode shows (style.css)
  Array.prototype.forEach.call(box.parentElement.children, function (child) {
    child.classList.add(child === box ? 'jn-ms-box' : 'jn-ms-menu');
  });
  box.after(out);

  var request, timer, categories;

  function el(tag, cls, text) {
    var node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text) node.textContent = text;
    return node;
  }

  // the API sends names with HTML entities
  function plain(html) {
    return new DOMParser().parseFromString(html, 'text/html').body.textContent;
  }

  function get(url, signal) {
    return fetch(url, { signal: signal }).then(function (res) {
      if (!res.ok) throw new Error(res.status);
      return res.json();
    });
  }

  // fetched once per page; a failure is retried the next time
  function loadCategories() {
    if (!categories) {
      categories = get(new URL(cfg.categories, window.location.href)).then(function (list) {
        return list
          .filter(function (c) { return c.count > 0 && c.slug !== 'uncategorized'; })
          .map(function (c) { return { name: plain(c.name), url: c.permalink }; });
      });
      categories.catch(function () { categories = null; });
    }
    return categories;
  }

  // a magnifier row; the part of the name that was not typed is bold
  function categoryRow(c, term) {
    var a = el('a', 'jn-ms-item');
    a.href = c.url;
    var name = el('span', 'jn-ms-name');
    var at = term ? c.name.toLowerCase().indexOf(term.toLowerCase()) : -1;
    if (at < 0) {
      name.textContent = c.name;
    } else {
      name.append(el('b', '', c.name.slice(0, at)), c.name.slice(at, at + term.length), el('b', '', c.name.slice(at + term.length)));
    }
    a.append(el('span', 'jn-ms-ico'), name);
    return a;
  }

  function productRow(p) {
    var a = el('a', 'jn-ms-item');
    a.href = p.permalink;
    var image = p.images && p.images[0];
    var img = el('img', 'jn-ms-img');
    img.src = image ? image.thumbnail || image.src : cfg.placeholder;
    img.alt = '';
    var price = el('span', 'jn-ms-price');
    price.innerHTML = p.price_html; // markup built by WooCommerce on the server
    a.append(img, el('span', 'jn-ms-name', plain(p.name)), price);
    return a;
  }

  function show(rows) {
    out.textContent = '';
    if (!rows.length) {
      out.appendChild(el('p', 'jn-ms-msg', cfg.none));
      return;
    }
    out.appendChild(el('p', 'jn-ms-head', cfg.suggest));
    rows.forEach(function (row) { out.appendChild(row); });
    out.scrollTop = 0;
  }

  function suggest() {
    clearTimeout(timer);
    if (request) request.abort();
    var term = input.value.trim();

    if (!term) {
      loadCategories().then(function (list) {
        if (input.value.trim()) return;
        if (list.length) show(list.map(function (c) { return categoryRow(c, ''); }));
        else out.textContent = '';
      }).catch(function () { out.textContent = ''; });
      return;
    }

    // wait for a pause in typing before asking the server
    timer = setTimeout(function () {
      request = new AbortController();
      var url = new URL(cfg.api, window.location.href);
      url.searchParams.set('search', term);
      url.searchParams.set('per_page', '6');
      var matching = loadCategories().catch(function () { return []; });
      Promise.all([get(url, request.signal), matching])
        .then(function (found) {
          if (input.value.trim() !== term) return;
          var lower = term.toLowerCase();
          var cats = found[1].filter(function (c) { return c.name.toLowerCase().indexOf(lower) >= 0; });
          show(found[0].map(productRow).concat(cats.map(function (c) { return categoryRow(c, term); })));
        })
        .catch(function (err) {
          if (err.name === 'AbortError') return;
          out.textContent = '';
          out.appendChild(el('p', 'jn-ms-msg', cfg.error));
        });
    }, 300);
  }

  input.addEventListener('input', suggest);
  form.addEventListener('submit', function (e) {
    if (!input.value.trim()) e.preventDefault();
  });

  var toggle = document.querySelector('#ast-mobile-header .menu-toggle');
  var headerSearch = document.querySelector('#ast-mobile-header .jn-hd-search');
  var pill = document.querySelector('#ast-mobile-header .ast-builder-grid-row');
  var closeButton = document.getElementById('menu-toggle-close');
  if (!toggle || !headerSearch || !pill || !closeButton) return;
  var openLabel = toggle.getAttribute('aria-label') || '';

  // capture phase: runs before Astra, so a tap on the open hamburger (now an X) closes instead of reopening
  document.addEventListener('click', function (e) {
    if (!e.target.closest('#ast-mobile-header .menu-toggle')) return;
    if (popup.classList.contains('active')) {
      e.stopPropagation();
      e.preventDefault();
      closeButton.click();
      return;
    }
    popup.classList.remove('jn-search-mode');
    popup.style.setProperty('--jn-menu-top', Math.round(pill.getBoundingClientRect().bottom + 10) + 'px');
  }, true);

  // the magnifier: the full-screen search, cursor in the box
  // (focus stays inside the tap handler, otherwise phones do not raise the keyboard)
  headerSearch.addEventListener('click', function () {
    var open = popup.classList.contains('active');
    if (open && popup.classList.contains('jn-search-mode')) {
      closeButton.click();
      return;
    }
    if (!open) toggle.click();
    popup.classList.add('jn-search-mode');
    input.focus({ preventScroll: true });
    suggest();
  });

  // the phone keyboard covers the page without resizing it: keep the search screen inside what is still visible
  var visible = window.visualViewport;
  if (visible) {
    var fit = function () {
      popup.style.setProperty('--jn-vv-top', visible.offsetTop + 'px');
      popup.style.setProperty('--jn-vv-height', visible.height + 'px');
    };
    visible.addEventListener('resize', fit);
    visible.addEventListener('scroll', fit);
    fit();
  }

  // every way of closing removes the popup's "active" class; closing also forgets the search
  var wasOpen = false;
  new MutationObserver(function () {
    var open = popup.classList.contains('active');
    document.documentElement.classList.toggle('jn-search-open', open && popup.classList.contains('jn-search-mode'));
    if (open === wasOpen) return;
    wasOpen = open;
    document.documentElement.classList.toggle('jn-menu-open', open);
    toggle.setAttribute('aria-label', open ? cfg.close : openLabel);
    if (open) return;
    clearTimeout(timer);
    if (request) request.abort();
    input.value = '';
    out.textContent = '';
  }).observe(popup, { attributes: true, attributeFilter: ['class'] });
})();
