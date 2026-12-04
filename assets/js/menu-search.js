/**
 * Mobile menu search: results show in the sheet, in place of the menu tiles, as a row of product cards.
 * Data: WooCommerce's public Store API. Without this script the form still submits to the product search page.
 */
(function () {
  var popup = document.getElementById('ast-mobile-popup');
  var cfg = window.jnMenuSearch;
  if (!popup || !cfg || !window.fetch || !window.AbortController) return;
  var content = popup.querySelector('.ast-mobile-popup-content');
  var form = content && content.querySelector('form.search-form');
  if (!form) return;
  var input = form.querySelector('input[name="s"]');

  // the block of the sheet that holds the search box = the ancestor whose siblings hold the menu
  var box = form;
  while (box.parentElement !== content && !box.parentElement.querySelector('.main-header-menu')) box = box.parentElement;

  var out = el('div', 'jn-ms');
  out.setAttribute('aria-live', 'polite');
  box.after(out);
  var request;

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

  function menuHidden(hidden) {
    Array.prototype.forEach.call(box.parentElement.children, function (child) {
      if (child !== box && child !== out) child.classList.toggle('jn-ms-hide', hidden);
    });
  }

  function reset() {
    if (request) request.abort();
    out.textContent = '';
    menuHidden(false);
  }

  function card(p) {
    var node = el('div', 'jn-ms-card');
    var image = p.images && p.images[0];

    var pic = el('a', 'jn-ms-pic');
    pic.href = p.permalink;
    pic.tabIndex = -1;
    pic.setAttribute('aria-hidden', 'true');
    var img = el('img');
    img.src = image ? image.thumbnail || image.src : cfg.placeholder;
    img.alt = '';
    pic.appendChild(img);
    if (p.on_sale) pic.appendChild(el('span', 'jn-ms-sale', 'SALE'));

    var info = el('div', 'jn-ms-info');
    var name = el('a', 'jn-ms-name', plain(p.name));
    name.href = p.permalink;
    var row = el('div', 'jn-ms-row');
    var price = el('span', 'jn-ms-price');
    price.innerHTML = p.price_html; // markup built by WooCommerce on the server

    // same rule as the shop card: a simple in-stock product goes into the cart (WooCommerce's own handler), anything else opens its page
    var cat = el('a', 'jn-ms-cat');
    var direct = !p.has_options && p.is_purchasable && p.is_in_stock;
    cat.href = p.permalink;
    cat.setAttribute('aria-label', (direct ? cfg.add : cfg.view).replace('%s', plain(p.name)));
    if (direct) {
      cat.className += ' add_to_cart_button ajax_add_to_cart';
      cat.setAttribute('data-product_id', p.id);
      cat.setAttribute('data-quantity', '1');
      cat.rel = 'nofollow';
    }

    row.append(price, cat);
    info.append(name, row);
    node.append(pic, info);
    return node;
  }

  function show(products) {
    out.textContent = '';
    if (!products.length) {
      out.appendChild(el('p', 'jn-ms-msg', cfg.none));
      return;
    }
    var track = el('div', 'jn-ms-track');
    products.forEach(function (p) { track.appendChild(card(p)); });

    var dots = el('div', 'jn-ms-dots');
    dots.setAttribute('aria-hidden', 'true');

    var all = el('a', 'jn-ms-all', cfg.all);
    var url = new URL(form.action);
    url.searchParams.set('s', input.value.trim());
    url.searchParams.set('post_type', 'product');
    all.href = url.href;
    out.append(track, dots, all);

    // one dot per screenful
    var max = track.scrollWidth - track.clientWidth;
    var pages = max > 4 ? Math.ceil(max / track.clientWidth) + 1 : 0;
    for (var i = 0; i < pages; i++) dots.appendChild(el('span'));
    function mark() {
      var current = max > 0 ? Math.round(track.scrollLeft / max * (pages - 1)) : 0;
      Array.prototype.forEach.call(dots.children, function (dot, n) { dot.classList.toggle('is-on', n === current); });
    }
    track.addEventListener('scroll', mark, { passive: true });
    mark();
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var term = input.value.trim();
    if (!term) {
      reset();
      return;
    }
    input.blur(); // closes the phone keyboard so the cards are visible
    if (request) request.abort();
    request = new AbortController();
    out.textContent = '';
    out.appendChild(el('p', 'jn-ms-msg', cfg.loading));
    menuHidden(true);

    var url = new URL(cfg.api, window.location.href);
    url.searchParams.set('search', term);
    url.searchParams.set('per_page', '6');
    fetch(url, { signal: request.signal })
      .then(function (res) {
        if (!res.ok) throw new Error(res.status);
        return res.json();
      })
      .then(show)
      .catch(function (err) {
        if (err.name === 'AbortError') return;
        out.textContent = '';
        out.appendChild(el('p', 'jn-ms-msg', cfg.error));
      });
  });

  input.addEventListener('input', function () {
    if (!input.value.trim()) reset();
  });
})();
