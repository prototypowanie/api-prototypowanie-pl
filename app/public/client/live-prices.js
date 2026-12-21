/* SPDX-License-Identifier: Apache-2.0 */
/* Prototypowanie.pl Universal Live Prices & Offer Widget (v1)
 * Served centrally from https://api.prototypowanie.pl/client/live-prices.js
 * Hydrates marketing sites & portals in real time from admin.prototypowanie.pl
 * via GET /api.php?op=offers/channel&channel=<channel_id>.
 */
(function (global) {
  'use strict';

  var scriptEl = document.currentScript || (function () {
    var scripts = document.querySelectorAll('script[data-channel], script[src*="live-prices.js"]');
    return scripts.length ? scripts[scripts.length - 1] : null;
  })();

  function normalizeBase(url) {
    return String(url || 'https://api.prototypowanie.pl').replace(/\/+$/, '');
  }

  function groupInt(n) {
    var s = String(Math.abs(Math.trunc(n)));
    return s.replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
  }

  function formatPrice(plan, fmt, vatBps) {
    if (!plan) return '';
    if (plan.quote_only) return 'Indywidualnie';
    var net = Number(plan.net_minor || 0);
    var bps = Number(vatBps || 0);
    var minor = fmt === 'gross' && bps > 0 ? Math.round(net * (1 + bps / 10000)) : net;
    var curr = String(plan.currency || 'PLN').toUpperCase();
    if ((fmt === 'compact' || !fmt) && minor % 100 === 0) {
      return groupInt(Math.round(minor / 100)) + ' ' + curr;
    }
    return (minor / 100).toLocaleString('pl-PL', {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2
    }) + ' ' + curr;
  }

  function formatUnit(plan) {
    if (!plan) return '';
    if (plan.unit) return String(plan.unit);
    if (plan.interval === 'month') return '/ mies.';
    if (plan.interval === 'year') return '/ rok';
    return '/ wdrożenie';
  }

  function applyChannel(channel) {
    if (!channel || !Array.isArray(channel.plans)) return;
    var byId = {};
    for (var i = 0; i < channel.plans.length; i++) {
      var p = channel.plans[i];
      if (p && p.id) byId[String(p.id)] = p;
    }

    var priceNodes = document.querySelectorAll('[data-offer-price]');
    for (var j = 0; j < priceNodes.length; j++) {
      var el = priceNodes[j];
      var pid = el.getAttribute('data-offer-price') || '';
      if (!byId[pid]) continue;
      var fmt = el.getAttribute('data-offer-format') || 'compact';
      var vat = el.getAttribute('data-offer-vat-bps') || '0';
      el.textContent = formatPrice(byId[pid], fmt, vat);
      el.setAttribute('data-offer-synced', '1');
      if (channel.plans_sha256) {
        el.setAttribute('data-offer-sha256', String(channel.plans_sha256));
      }
    }

    var nameNodes = document.querySelectorAll('[data-offer-name]');
    for (var k = 0; k < nameNodes.length; k++) {
      var nel = nameNodes[k];
      var npid = nel.getAttribute('data-offer-name') || '';
      if (byId[npid] && byId[npid].name) nel.textContent = String(byId[npid].name);
    }

    var unitNodes = document.querySelectorAll('[data-offer-unit]');
    for (var u = 0; u < unitNodes.length; u++) {
      var uel = unitNodes[u];
      var upid = uel.getAttribute('data-offer-unit') || '';
      if (byId[upid]) uel.textContent = formatUnit(byId[upid]);
    }

    var hrefNodes = document.querySelectorAll('[data-offer-href]');
    for (var h = 0; h < hrefNodes.length; h++) {
      var hel = hrefNodes[h];
      var hpid = hel.getAttribute('data-offer-href') || '';
      if (byId[hpid] && channel.domain) {
        hel.setAttribute('href', 'https://' + String(channel.domain) + '/?plan=' + encodeURIComponent(hpid));
      }
    }

    try {
      document.dispatchEvent(new CustomEvent('prototypowanie:offers-loaded', { detail: channel }));
    } catch (_err) {
      // ignore in older environments
    }
  }

  function fetchChannel(channelId, apiBase) {
    var base = normalizeBase(apiBase);
    var url = base + '/api.php?op=offers/channel&channel=' + encodeURIComponent(String(channelId || ''));
    return fetch(url, { mode: 'cors', credentials: 'omit' })
      .then(function (res) {
        if (!res.ok) throw new Error('HTTP ' + res.status);
        return res.json();
      })
      .then(function (data) {
        if (!data || !data.ok || !data.channel) throw new Error('Invalid offers payload');
        return data.channel;
      });
  }

  function refresh(channelId, apiBase) {
    var cid = channelId || (scriptEl && scriptEl.getAttribute('data-channel')) || '';
    if (!cid) return Promise.resolve(null);
    var base = apiBase || (scriptEl && scriptEl.getAttribute('data-api-base')) || 'https://api.prototypowanie.pl';
    return fetchChannel(cid, base).then(function (ch) {
      applyChannel(ch);
      return ch;
    });
  }

  global.PrototypowanieLivePrices = {
    refresh: refresh,
    fetchChannel: fetchChannel,
    formatPrice: formatPrice,
    applyChannel: applyChannel
  };

  if (scriptEl && scriptEl.getAttribute('data-channel')) {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', function () {
        refresh().catch(function () {});
      });
    } else {
      refresh().catch(function () {});
    }
  }
})(window);
