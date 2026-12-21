/* SPDX-License-Identifier: Apache-2.0 */
/* Prototypowanie.pl Thin Payment & NIP Autocomplete Client (v1)
 * Served centrally from https://api.prototypowanie.pl/client/payment-form.js
 * Prices/offers are loaded from the SaaS site (pricesUrl or plans), while NIP/VAT-UE/KRS
 * lookup, EU VAT rules, and checkout submission are maintained in one place.
 */
(function (global) {
  'use strict';

  var EU_COUNTRIES = [
    'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR',
    'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL',
    'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE'
  ];

  var COUNTRY_OPTIONS = [
    ['PL', 'PL — Polska (VAT 23%)'],
    ['DE', 'DE — Niemcy (UE)'],
    ['CZ', 'CZ — Czechy (UE)'],
    ['SK', 'SK — Słowacja (UE)'],
    ['LT', 'LT — Litwa (UE)'],
    ['NL', 'NL — Holandia (UE)'],
    ['FR', 'FR — Francja (UE)'],
    ['IE', 'IE — Irlandia (UE)'],
    ['AT', 'AT — Austria (UE)'],
    ['BE', 'BE — Belgia (UE)'],
    ['BG', 'BG — Bułgaria (UE)'],
    ['HR', 'HR — Chorwacja (UE)'],
    ['CY', 'CY — Cypr (UE)'],
    ['DK', 'DK — Dania (UE)'],
    ['EE', 'EE — Estonia (UE)'],
    ['FI', 'FI — Finlandia (UE)'],
    ['GR', 'GR — Grecja (UE)'],
    ['ES', 'ES — Hiszpania (UE)'],
    ['LU', 'LU — Luksemburg (UE)'],
    ['LV', 'LV — Łotwa (UE)'],
    ['MT', 'MT — Malta (UE)'],
    ['PT', 'PT — Portugalia (UE)'],
    ['RO', 'RO — Rumunia (UE)'],
    ['SI', 'SI — Słowenia (UE)'],
    ['SE', 'SE — Szwecja (UE)'],
    ['HU', 'HU — Węgry (UE)'],
    ['IT', 'IT — Włochy (UE)'],
    ['GB', 'GB — Wielka Brytania (Eksport 0%)'],
    ['CH', 'CH — Szwajcaria (Eksport 0%)'],
    ['NO', 'NO — Norwegia (Eksport 0%)'],
    ['US', 'US — USA / Poza UE (Eksport 0%)']
  ];

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function normalizeIdentifier(raw) {
    return String(raw || '')
      .trim()
      .replace(/^(NIP|VAT)\s*:\s*/i, '')
      .replace(/[\s.-]+/g, '')
      .toUpperCase();
  }

  function isReadyIdentifier(clean) {
    return /^\d{10}$/.test(clean) || /^KRS\d{10}$/.test(clean) || /^[A-Z]{2}[A-Z0-9]{6,14}$/.test(clean);
  }

  function formatMoney(minor, currency) {
    var curr = (currency || 'PLN').toUpperCase();
    return (Number(minor || 0) / 100).toLocaleString('pl-PL', {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2
    }) + ' ' + curr;
  }

  function computeVat(netMinor, country, nipOrVat) {
    var cc = String(country || 'PL').toUpperCase();
    var cleanVat = normalizeIdentifier(nipOrVat);
    var bps = 2300;
    var rule = 'PL VAT 23%';
    if (cc !== 'PL') {
      if (EU_COUNTRIES.indexOf(cc) >= 0 && /^[A-Z]{2}[A-Z0-9]{6,14}$/.test(cleanVat)) {
        bps = 0;
        rule = 'EU Reverse Charge 0% (VAT-UE)';
      } else if (EU_COUNTRIES.indexOf(cc) >= 0) {
        bps = 2300;
        rule = 'EU bez aktywnego VAT-UE (23%)';
      } else {
        bps = 0;
        rule = 'Eksport usług poza UE (0%)';
      }
    }
    var vat = Math.round(Number(netMinor || 0) * (bps / 10000));
    return {
      vat_bps: bps,
      vat_minor: vat,
      gross_minor: Number(netMinor || 0) + vat,
      rule: rule
    };
  }

  function normalizePlans(raw) {
    var arr = Array.isArray(raw)
      ? raw
      : (raw && Array.isArray(raw.packages) ? raw.packages
        : (raw && Array.isArray(raw.plans) ? raw.plans
          : (raw && raw.channel && Array.isArray(raw.channel.plans) ? raw.channel.plans : [])));
    return arr.map(function (p) {
      var curr = String(p.currency || 'PLN').toUpperCase();
      var net = Number(p.net_minor || 0);
      var quoteOnly = Boolean(p.quote_only);
      return {
        id: String(p.id || ''),
        name: String(p.name || p.id || ''),
        sub_pl: String(p.sub_pl || ''),
        mode: String(p.mode || 'payment'),
        interval: String(p.interval || 'one_time'),
        net_minor: net,
        currency: curr,
        quote_only: quoteOnly,
        featured: Boolean(p.featured),
        supports_addon_support: Boolean(p.supports_addon_support),
        support_addon_minor: Number(p.support_addon_minor || 0),
        price_label: String(p.price_label || (quoteOnly ? 'Indywidualnie' : formatMoney(net, curr))),
        unit: String(p.unit || (p.interval === 'month' ? '/ mies.' : (p.interval === 'year' ? '/ rok' : '/ jednorazowo')))
      };
    }).filter(function (p) { return p.id !== ''; });
  }

  function resolveEl(target) {
    if (!target) return null;
    if (typeof target === 'string') return document.querySelector(target);
    return target;
  }

  function attachController(els, opts) {
    var state = {
      plans: normalizePlans(opts.plans || []),
      activePlan: String(opts.selectedPlan || ''),
      lastLookupKey: '',
      lastAutoTenant: String(opts.defaultTenantSlug || 'firma.internal'),
      debounceTimer: null
    };

    if (!state.activePlan && state.plans.length) {
      var feat = state.plans.find(function (p) { return p.featured; });
      state.activePlan = (feat || state.plans[0]).id;
    }

    function currentPlan() {
      return state.plans.find(function (p) { return p.id === state.activePlan; }) || state.plans[0] || null;
    }

    function setLookupStatus(cls, text) {
      if (!els.nipStatus) return;
      els.nipStatus.className = 'lookup-status ppf-lookup-status' + (cls ? (' ' + cls) : '');
      els.nipStatus.textContent = text;
    }

    function renderPlans() {
      if (!els.planList) return;
      if (!state.plans.length) {
        els.planList.innerHTML = '<div class="ppf-empty">Ładowanie cennika ze strony SaaS...</div>';
        return;
      }
      if (!state.plans.some(function (p) { return p.id === state.activePlan; })) {
        var feat = state.plans.find(function (p) { return p.featured; });
        state.activePlan = (feat || state.plans[0]).id;
      }
      els.planList.innerHTML = state.plans.map(function (p) {
        var active = p.id === state.activePlan;
        return '<label class="pkg-opt ppf-plan-opt' + (active ? ' active' : '') + '">'
          + '<input type="radio" name="selected_pkg" value="' + esc(p.id) + '"' + (active ? ' checked' : '') + '>'
          + '<div><strong>' + esc(p.name) + '</strong> &middot; <strong>' + esc(p.price_label) + '</strong> <small>' + esc(p.unit) + '</small>'
          + (p.sub_pl ? ('<p>' + esc(p.sub_pl) + '</p>') : '')
          + '</div></label>';
      }).join('');
      els.planList.querySelectorAll('input[name="selected_pkg"]').forEach(function (inp) {
        inp.addEventListener('change', function () {
          state.activePlan = inp.value;
          renderPlans();
          updateTotals();
        });
      });
    }

    function updateTotals() {
      var pkg = currentPlan();
      if (!pkg || !els.totalsBox) return;
      if (els.supportWrap) {
        els.supportWrap.style.display = pkg.supports_addon_support ? 'block' : 'none';
        if (!pkg.supports_addon_support && els.supportChk) els.supportChk.checked = false;
      }
      if (pkg.quote_only) {
        els.totalsBox.innerHTML = '<div><span>Wycena</span><strong>Indywidualna (MSP / Multi-Org)</strong></div>';
        if (els.submitBtn) els.submitBtn.textContent = opts.quoteButtonLabel || 'Wyślij zapytanie o wycenę';
        return;
      }
      if (els.submitBtn) els.submitBtn.textContent = opts.submitLabel || 'Utwórz zamówienie i przejdź do płatności →';
      var addon = (els.supportChk && els.supportChk.checked) ? pkg.support_addon_minor : 0;
      var net = pkg.net_minor + addon;
      var cc = (els.countrySel ? els.countrySel.value : 'PL') || 'PL';
      var nipVal = els.nipInput ? els.nipInput.value : '';
      var calc = computeVat(net, cc, nipVal);
      els.totalsBox.innerHTML = '<div><span>Pakiet</span><strong>' + esc(pkg.name) + '</strong></div>'
        + '<div><span>Netto</span><strong>' + esc(formatMoney(net, pkg.currency)) + '</strong></div>'
        + '<div><span>' + esc(calc.rule) + '</span><strong>' + esc(formatMoney(calc.vat_minor, pkg.currency)) + '</strong></div>'
        + '<div><span>Do zapłaty brutto</span><strong>' + esc(formatMoney(calc.gross_minor, pkg.currency)) + '</strong></div>';
    }

    async function runLookup(force) {
      if (!els.nipInput) return;
      var clean = normalizeIdentifier(els.nipInput.value);
      if (!clean) {
        if (force) setLookupStatus('warn', 'Wpisz NIP (10 cyfr), VAT-UE (np. PL..., DE..., CZ...) lub KRS.');
        return;
      }
      if (!force && !isReadyIdentifier(clean)) return;
      var ccHint = (els.countrySel ? els.countrySel.value : 'PL').toUpperCase();
      var reqKey = clean + '|' + ccHint;
      if (!force && reqKey === state.lastLookupKey) return;
      state.lastLookupKey = reqKey;

      if (els.lookupBtn) els.lookupBtn.disabled = true;
      setLookupStatus('loading', 'Sprawdzam dane firmy w centralnym routerze (prototypowanie.pl / MF / VIES / KRS)...');
      try {
        var base = opts.lookupUrl || '/api.php?op=company/lookup';
        var sep = base.indexOf('?') >= 0 ? '&' : '?';
        var url = base + sep + 'nip=' + encodeURIComponent(clean) + '&country=' + encodeURIComponent(ccHint);
        var res = await fetch(url, { headers: opts.lookupHeaders || { 'Accept': 'application/json' } });
        var data = await res.json();
        if (!res.ok || !data || !data.ok) {
          throw new Error((data && data.error) || ('Błąd HTTP ' + res.status));
        }
        var comp = data.company || {};
        if (comp.country && els.countrySel && els.countrySel.querySelector('option[value="' + comp.country + '"]')) {
          els.countrySel.value = comp.country;
        }
        if (comp.nip || comp.vat_id) {
          var preferredId = (comp.country === 'PL' && comp.nip) ? comp.nip : (comp.vat_id || comp.nip);
          if (preferredId && normalizeIdentifier(els.nipInput.value) === clean) {
            els.nipInput.value = preferredId;
            state.lastLookupKey = normalizeIdentifier(preferredId) + '|' + (els.countrySel ? els.countrySel.value : 'PL').toUpperCase();
          }
        }
        if (comp.name && els.nameInput) els.nameInput.value = comp.name;
        if (comp.address && els.addrInput) els.addrInput.value = comp.address;
        if (comp.suggested_tenant_slug && els.tenantInput) {
          var curTenant = (els.tenantInput.value || '').trim();
          if (!curTenant || curTenant === 'firma.internal' || curTenant === state.lastAutoTenant) {
            els.tenantInput.value = comp.suggested_tenant_slug;
            state.lastAutoTenant = comp.suggested_tenant_slug;
          }
        }
        updateTotals();
        var suffix = data.cached ? ' [cache]' : (data.source ? (' [' + data.source + ']') : '');
        if (data.found && !data.name_redacted) {
          setLookupStatus('ok', (data.message || 'Uzupełniono dane firmy.') + suffix);
        } else {
          setLookupStatus('warn', (data.message || 'Zweryfikowano numer — sprawdź pola firmy.') + suffix);
        }
      } catch (err) {
        setLookupStatus('err', (err && err.message) || 'Nie udało się pobrać danych firmy.');
      } finally {
        if (els.lookupBtn) els.lookupBtn.disabled = false;
      }
    }

    async function loadPricesFromSaas() {
      if (!opts.pricesUrl) return;
      try {
        var res = await fetch(opts.pricesUrl, { headers: { 'Accept': 'application/json' } });
        if (!res.ok) return;
        var data = await res.json();
        var loaded = normalizePlans(data);
        if (loaded.length) {
          state.plans = loaded;
          renderPlans();
          updateTotals();
        }
      } catch (_) {
        // Keep preloaded SaaS plans if live refresh is temporarily unavailable.
      }
    }

    if (els.supportChk) els.supportChk.addEventListener('change', updateTotals);
    if (els.countrySel) els.countrySel.addEventListener('change', updateTotals);
    if (els.nipInput) {
      els.nipInput.addEventListener('input', function () {
        updateTotals();
        clearTimeout(state.debounceTimer);
        var clean = normalizeIdentifier(els.nipInput.value);
        if (isReadyIdentifier(clean)) {
          state.debounceTimer = setTimeout(function () { runLookup(false); }, 550);
        }
      });
      els.nipInput.addEventListener('blur', function () {
        clearTimeout(state.debounceTimer);
        if (isReadyIdentifier(normalizeIdentifier(els.nipInput.value))) {
          runLookup(false);
        }
      });
      els.nipInput.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter') {
          ev.preventDefault();
          clearTimeout(state.debounceTimer);
          runLookup(true);
        }
      });
    }
    if (els.lookupBtn) {
      els.lookupBtn.addEventListener('click', function () {
        clearTimeout(state.debounceTimer);
        runLookup(true);
      });
    }

    if (els.form && opts.submitUrl) {
      els.form.addEventListener('submit', async function (ev) {
        ev.preventDefault();
        if (els.msgBox) els.msgBox.style.display = 'none';
        if (els.submitBtn) els.submitBtn.disabled = true;
        var payload = {
          plan_id: state.activePlan,
          buyer_name: els.nameInput ? els.nameInput.value : '',
          buyer_country: els.countrySel ? els.countrySel.value : 'PL',
          buyer_nip: els.nipInput ? els.nipInput.value : '',
          buyer_vat_id: els.nipInput ? els.nipInput.value : '',
          buyer_address: els.addrInput ? els.addrInput.value : '',
          add_support: els.supportChk ? Boolean(els.supportChk.checked) : false
        };
        if (els.tenantInput) payload.tenant_slug = els.tenantInput.value;
        try {
          var headers = Object.assign({ 'Content-Type': 'application/json', 'Accept': 'application/json' }, opts.submitHeaders || {});
          var res = await fetch(opts.submitUrl, {
            method: 'POST',
            headers: headers,
            body: JSON.stringify(payload)
          });
          var data = await res.json();
          if (!res.ok || !data || !data.ok) {
            throw new Error((data && data.error) || ('Błąd HTTP ' + res.status));
          }
          if (typeof opts.onSuccess === 'function') {
            opts.onSuccess(data);
          } else if (data.checkout_url) {
            window.location.href = data.checkout_url;
          } else if (els.msgBox) {
            els.msgBox.className = 'notice ok';
            els.msgBox.textContent = data.message || 'Zapisano zamówienie.';
            els.msgBox.style.display = 'block';
          }
        } catch (err) {
          if (els.msgBox) {
            els.msgBox.className = 'notice err';
            els.msgBox.textContent = (err && err.message) || 'Błąd podczas wysyłania formularza.';
            els.msgBox.style.display = 'block';
          }
        } finally {
          if (els.submitBtn) els.submitBtn.disabled = false;
        }
      });
    }

    renderPlans();
    updateTotals();
    if (opts.pricesUrl) loadPricesFromSaas();

    return {
      runLookup: runLookup,
      updateTotals: updateTotals,
      reloadPrices: loadPricesFromSaas,
      getActivePlan: function () { return currentPlan(); }
    };
  }

  function mount(containerOrSelector, opts) {
    var root = resolveEl(containerOrSelector);
    if (!root) throw new Error('PrototypowaniePaymentForm: container not found');
    var optionsHtml = COUNTRY_OPTIONS.map(function (pair) {
      return '<option value="' + pair[0] + '"' + (pair[0] === 'PL' ? ' selected' : '') + '>' + esc(pair[1]) + '</option>';
    }).join('');
    root.innerHTML = ''
      + '<div class="ppf-grid">'
      + '  <div class="ppf-card"><h3>Wybierz plan / ofertę</h3><div data-ppf="planList" class="ppf-plan-list"></div></div>'
      + '  <div class="ppf-card"><h3>Dane do faktury i płatności</h3>'
      + '    <form data-ppf="form">'
      + '      <div class="ppf-row">'
      + '        <div class="ppf-field"><label>NIP / VAT-UE (lub KRS)</label>'
      + '          <div class="ppf-nip-row"><input data-ppf="nip" name="buyer_nip" type="text" placeholder="np. 5252344078, CZ27082440, KRS0000240611">'
      + '          <button data-ppf="lookupBtn" type="button" class="ppf-btn-ghost">Pobierz dane firmy</button></div>'
      + '        </div>'
      + '        <div class="ppf-field"><label>Kraj (ISO)</label><select data-ppf="country" name="buyer_country">' + optionsHtml + '</select></div>'
      + '      </div>'
      + '      <div data-ppf="nipStatus" class="ppf-lookup-status" aria-live="polite">Wpisz NIP (10 cyfr), VAT-UE lub KRS — nazwa firmy, adres i VAT uzupełnią się automatycznie.</div>'
      + '      <div class="ppf-field"><label>Nazwa firmy / nabywcy</label><input data-ppf="name" name="buyer_name" type="text" placeholder="Firma Sp. z o.o." required></div>'
      + '      <div class="ppf-field"><label>Adres rozliczeniowy</label><input data-ppf="addr" name="buyer_address" type="text" placeholder="ul. Przykładowa 1, 00-001 Warszawa"></div>'
      + (opts.showTenantField ? ('<div class="ppf-field"><label>Domena / identyfikator tenanta</label><input data-ppf="tenant" name="tenant_slug" type="text" value="' + esc(opts.defaultTenantSlug || 'firma.internal') + '" required></div>') : '')
      + '      <div data-ppf="supportWrap" class="ppf-field" style="display:none;"><label><input data-ppf="supportChk" type="checkbox"> Dodaj roczne wsparcie i aktualizacje</label></div>'
      + '      <div data-ppf="totalsBox" class="ppf-totals"></div>'
      + '      <div data-ppf="msgBox" class="notice" style="display:none;"></div>'
      + '      <button data-ppf="submitBtn" type="submit" class="ppf-btn-primary">' + esc(opts.submitLabel || 'Przejdź do płatności →') + '</button>'
      + '    </form>'
      + '  </div>'
      + '</div>';

    return attachController({
      planList: root.querySelector('[data-ppf="planList"]'),
      form: root.querySelector('[data-ppf="form"]'),
      nipInput: root.querySelector('[data-ppf="nip"]'),
      lookupBtn: root.querySelector('[data-ppf="lookupBtn"]'),
      countrySel: root.querySelector('[data-ppf="country"]'),
      nipStatus: root.querySelector('[data-ppf="nipStatus"]'),
      nameInput: root.querySelector('[data-ppf="name"]'),
      addrInput: root.querySelector('[data-ppf="addr"]'),
      tenantInput: root.querySelector('[data-ppf="tenant"]'),
      supportWrap: root.querySelector('[data-ppf="supportWrap"]'),
      supportChk: root.querySelector('[data-ppf="supportChk"]'),
      totalsBox: root.querySelector('[data-ppf="totalsBox"]'),
      msgBox: root.querySelector('[data-ppf="msgBox"]'),
      submitBtn: root.querySelector('[data-ppf="submitBtn"]')
    }, opts || {});
  }

  function bindExisting(opts) {
    opts = opts || {};
    return attachController({
      planList: resolveEl(opts.planList),
      form: resolveEl(opts.form),
      nipInput: resolveEl(opts.nipInput),
      lookupBtn: resolveEl(opts.lookupBtn),
      countrySel: resolveEl(opts.countrySel),
      nipStatus: resolveEl(opts.nipStatus),
      nameInput: resolveEl(opts.nameInput),
      addrInput: resolveEl(opts.addrInput),
      tenantInput: resolveEl(opts.tenantInput),
      supportWrap: resolveEl(opts.supportWrap),
      supportChk: resolveEl(opts.supportChk),
      totalsBox: resolveEl(opts.totalsBox),
      msgBox: resolveEl(opts.msgBox),
      submitBtn: resolveEl(opts.submitBtn)
    }, opts);
  }

  global.PrototypowaniePaymentForm = {
    version: '1.0.0',
    EU_COUNTRIES: EU_COUNTRIES,
    normalizeIdentifier: normalizeIdentifier,
    isReadyIdentifier: isReadyIdentifier,
    computeVat: computeVat,
    formatMoney: formatMoney,
    mount: mount,
    bindExisting: bindExisting
  };
})(typeof window !== 'undefined' ? window : globalThis);
