/* SEO & Schema.org – live preview for the SEO field. No build step. */
(function () {
  'use strict';

  // Google cuts titles at roughly 580px (20px Arial) and descriptions at
  // roughly 920px on desktop (about 155–160 characters).
  const TITLE_MAX_PX = 580;
  const TITLE_MIN_PX = 250;
  const DESC_MAX = 160;
  const DESC_MIN = 70;

  let canvas;
  function textWidth(text, font) {
    canvas = canvas || document.createElement('canvas');
    const ctx = canvas.getContext('2d');
    ctx.font = font;
    return Math.ceil(ctx.measureText(text).width);
  }

  function truncatePx(text, maxPx, font) {
    if (textWidth(text, font) <= maxPx) return text;
    const words = text.split(' ');
    let out = '';
    for (const word of words) {
      const next = out ? out + ' ' + word : word;
      if (textWidth(next + ' ...', font) > maxPx) break;
      out = next;
    }
    return (out || text.slice(0, 40)) + ' ...';
  }

  function truncateChars(text, max) {
    if (text.length <= max) return text;
    const cut = text.slice(0, max);
    const space = cut.lastIndexOf(' ');
    return (space > max * 0.6 ? cut.slice(0, space) : cut) + ' ...';
  }

  function format(template, vars) {
    return template.replace(/\{(\w+)\}/g, (m, key) => (key in vars ? vars[key] : ''));
  }

  class Field {
    constructor(config) {
      this.config = config;
      this.root = document.getElementById(config.id);
      if (!this.root) return;

      this.imageUrl = config.imageUrl;
      this.inputs = {};
      this.root.querySelectorAll('[data-seos-input]').forEach((el) => {
        this.inputs[el.dataset.seosInput] = el;
        el.addEventListener('input', () => this.update());
        el.addEventListener('change', () => this.update());
      });

      this.setupTabs();
      this.setupNetworkSwitch();
      this.setupTitleSource();
      this.setupImageSelect();
      this.setupAdvancedDot();
      this.setupSchema();
      this.update();
    }

    val(key) {
      const el = this.inputs[key];
      if (el && el.type === 'checkbox') return el.checked ? '1' : '';
      return el ? el.value.trim() : '';
    }

    // Tabs ------------------------------------------------------------------

    setupTabs() {
      const tabs = this.root.querySelectorAll('[data-seos-tab]');
      tabs.forEach((tab) => {
        tab.addEventListener('click', () => {
          tabs.forEach((t) => {
            const active = t === tab;
            t.classList.toggle('is-active', active);
            t.setAttribute('aria-selected', active ? 'true' : 'false');
          });
          this.root.querySelectorAll('[data-seos-panel]').forEach((panel) => {
            panel.classList.toggle('hidden', panel.dataset.seosPanel !== tab.dataset.seosTab);
          });
        });
      });
    }

    setupNetworkSwitch() {
      const buttons = this.root.querySelectorAll('[data-seos-network]');
      buttons.forEach((btn) => {
        btn.addEventListener('click', () => {
          buttons.forEach((b) => b.classList.toggle('active', b === btn));
          this.root.querySelectorAll('[data-seos-card]').forEach((card) => {
            card.classList.toggle('hidden', card.dataset.seosCard !== btn.dataset.seosNetwork);
          });
        });
      });
    }

    // The entry title, live, so the preview follows while typing it --------

    setupTitleSource() {
      const form = this.root.closest('form');
      if (!form) return;
      const candidates = form.querySelectorAll('input[name="title"], input[name$="[title]"]');
      this.titleInput = Array.from(candidates).find(
        (el) => !el.name.includes('fields]') && !el.name.startsWith('fields[') && !this.root.contains(el)
      );
      if (this.titleInput) {
        this.titleInput.addEventListener('input', () => this.update());
      }
    }

    elementTitle() {
      if (this.titleInput && this.titleInput.value.trim() !== '') {
        return this.titleInput.value.trim();
      }
      return this.config.elementTitle || '';
    }

    // Image select: watch the hidden inputs Craft adds/removes --------------

    setupImageSelect() {
      const wrap = this.root.querySelector('[data-seos-image-select]');
      if (!wrap) return;
      let lastId = this.currentImageId(wrap);
      const observer = new MutationObserver(() => {
        const id = this.currentImageId(wrap);
        if (id === lastId) return;
        lastId = id;
        this.onImageChange(id);
      });
      observer.observe(wrap, { childList: true, subtree: true, attributes: true, attributeFilter: ['value'] });
    }

    currentImageId(wrap) {
      const input = Array.from(wrap.querySelectorAll('input[type="hidden"]')).find(
        (el) => el.name && el.name.includes('[ogImageId]') && el.value
      );
      if (input) return input.value;
      const element = wrap.querySelector('.element[data-id]');
      return element ? element.dataset.id : null;
    }

    onImageChange(id) {
      if (!id) {
        this.imageUrl = null;
        this.update();
        return;
      }
      Craft.sendActionRequest('GET', this.config.imageAction, {
        params: { assetId: id, siteId: this.config.siteId },
      })
        .then((response) => {
          this.imageUrl = response.data.url;
          this.update();
        })
        .catch(() => {});
    }

    setupAdvancedDot() {
      const dot = this.root.querySelector('[data-seos-advanced-dot]');
      const panel = this.root.querySelector('[data-seos-panel="advanced"]');
      if (!dot || !panel) return;
      const refresh = () => {
        const changed =
          Array.from(panel.querySelectorAll('.lightswitch')).some((ls) => ls.classList.contains('on')) ||
          Array.from(panel.querySelectorAll('input[type="url"]')).some((el) => el.value.trim() !== '');
        dot.classList.toggle('hidden', !changed);
      };
      panel.addEventListener('change', refresh);
      panel.addEventListener('input', refresh);
      panel.addEventListener('click', () => setTimeout(refresh, 0));
    }

    // schema.org tab: rebuild the JSON-LD preview on the server -------------

    setupSchema() {
      const panel = this.root.querySelector('[data-seos-panel="schema"]');
      if (!panel || !this.config.schema) return;
      this.schemaPanel = panel;
      let timer;
      const schedule = () => {
        clearTimeout(timer);
        timer = setTimeout(() => this.refreshSchema(), 450);
      };
      panel.addEventListener('input', schedule);
      panel.addEventListener('change', schedule);

      // The lightswitch is a button; it fires 'change' on its hidden input via jQuery only.
      const toggle = panel.querySelector('[data-seos-schema-disabled]') || panel.querySelector('.lightswitch');
      if (toggle) {
        if (window.jQuery) {
          window.jQuery(toggle).on('change', schedule);
        }
        toggle.addEventListener('click', () => setTimeout(schedule, 0));
      }
    }

    schemaDisabled() {
      const input = this.schemaPanel.querySelector('input[name$="[schema][disabled]"]');
      return !!(input && input.value && input.value !== '0');
    }

    refreshSchema() {
      const panel = this.schemaPanel;
      const disabled = this.schemaDisabled();
      const body = panel.querySelector('[data-seos-schema-body]');
      if (body) body.hidden = disabled;

      const values = {};
      panel.querySelectorAll('[data-seos-schema-path]').forEach((el) => {
        if (el.value.trim() !== '') values[el.dataset.seosSchemaPath] = el.value;
      });

      const dot = this.root.querySelector('[data-seos-schema-dot]');
      if (disabled) {
        if (dot) dot.classList.add('hidden');
        return;
      }

      Craft.sendActionRequest('POST', this.config.schema.action, {
        data: {
          elementId: this.config.schema.elementId,
          siteId: this.config.schema.siteId,
          values,
          disabled: disabled ? 1 : 0,
        },
      })
        .then((response) => {
          const data = response.data || {};
          panel.querySelector('[data-seos-schema-json]').textContent = data.json || '';
          const status = panel.querySelector('[data-seos-schema-status]');
          const missing = data.missing || [];
          status.classList.toggle('is-missing', missing.length > 0);
          status.textContent = missing.length
            ? this.config.t.missing.replace('{list}', missing.join(', '))
            : this.config.t.schemaOk;
          if (dot) dot.classList.toggle('hidden', missing.length === 0);
        })
        .catch(() => {});
    }

    // Rendering -------------------------------------------------------------

    computed() {
      const c = this.config;
      const metaTitle = this.val('metaTitle');
      const title = metaTitle || this.elementTitle();

      let fullTitle;
      if (!metaTitle && c.isHomepage && c.homepageTitle) {
        fullTitle = c.homepageTitle;
      } else if (metaTitle && this.val('titleOnly')) {
        fullTitle = metaTitle;
      } else if (!title) {
        fullTitle = c.siteName;
      } else {
        fullTitle = format(c.titleTemplate || '{title}', { title, siteName: c.siteName }).trim();
      }

      const description = this.val('metaDescription') || c.fallbackDescription || '';
      const ogFallback = !metaTitle && c.isHomepage ? (c.homepageTitle || c.siteName) : (title || c.siteName);
      const ogTitle = this.val('ogTitle') || ogFallback;
      const ogDescription = this.val('ogDescription') || description;

      let host = '';
      let path = [];
      try {
        const url = new URL(c.url, window.location.href);
        host = url.host.replace(/^www\./, '');
        path = url.pathname.split('/').filter(Boolean);
      } catch (e) {}

      return {
        fullTitle,
        description,
        ogTitle,
        ogDescription,
        host,
        breadcrumb: [(c.url || '').replace(/^(https?:\/\/[^/]+).*$/, '$1')].concat(path).join(' › '),
        image: this.imageUrl || c.fallbackImageUrl,
      };
    }

    out(name, text) {
      this.root.querySelectorAll('[data-seos-out="' + name + '"]').forEach((el) => {
        el.textContent = text;
      });
    }

    update() {
      const c = this.config;
      const v = this.computed();

      // Google
      this.out('siteName', c.siteName);
      this.out('initial', (c.siteName || '?').trim().charAt(0).toUpperCase());
      this.out('breadcrumb', v.breadcrumb);
      this.out('fullTitle', truncatePx(v.fullTitle, TITLE_MAX_PX, '20px Arial'));
      this.out('description', truncateChars(v.description, DESC_MAX));

      // Social
      this.out('domain', v.host);
      this.out('from', c.t.from ? c.t.from.replace('{host}', v.host) : 'From ' + v.host);
      this.out('ogTitle', v.ogTitle);
      this.out('ogDescription', v.ogDescription);
      this.root.querySelectorAll('[data-seos-out="image"]').forEach((el) => {
        el.style.backgroundImage = v.image ? 'url("' + v.image.replace(/"/g, '%22') + '")' : '';
        el.textContent = v.image ? '' : c.t.noImage;
      });

      // Placeholders follow the fallbacks
      if (this.inputs.metaTitle) this.inputs.metaTitle.placeholder = this.elementTitle();
      if (this.inputs.ogTitle) this.inputs.ogTitle.placeholder = v.ogTitle && !this.val('ogTitle') ? v.ogTitle : (this.val('metaTitle') || this.elementTitle());
      if (this.inputs.ogDescription) this.inputs.ogDescription.placeholder = v.description;

      // Meters
      const titlePx = textWidth(v.fullTitle, '20px Arial');
      this.meter('title', {
        empty: !this.val('metaTitle') && !this.elementTitle(),
        state: titlePx > TITLE_MAX_PX ? 'long' : titlePx < TITLE_MIN_PX ? 'short' : 'good',
        ratio: titlePx / TITLE_MAX_PX,
        detail: c.t.chars.replace('{n}', v.fullTitle.length) + ' · ' + titlePx + ' px',
      });
      this.meter('description', {
        empty: !this.val('metaDescription'),
        state: v.description.length > DESC_MAX ? 'long' : v.description.length < DESC_MIN ? 'short' : 'good',
        ratio: v.description.length / DESC_MAX,
        detail: c.t.chars.replace('{n}', v.description.length),
      });
    }

    meter(name, m) {
      const el = this.root.querySelector('[data-seos-meter="' + name + '"]');
      if (!el) return;
      if (!el.firstChild) {
        el.innerHTML =
          '<span class="seos-meter__bar"><span class="seos-meter__fill"></span></span>' +
          '<span class="seos-meter__detail"></span><span class="seos-meter__status"></span>';
      }
      const t = this.config.t;
      const state = m.empty && name === 'description' && !this.config.fallbackDescription ? 'empty' : m.state;
      el.dataset.state = state;
      el.querySelector('.seos-meter__fill').style.width = Math.min(100, Math.round(m.ratio * 100)) + '%';
      el.querySelector('.seos-meter__detail').textContent = m.detail;
      const status = state === 'empty' ? t.empty : state === 'long' ? t.tooLong : state === 'short' ? t.tooShort : t.good;
      el.querySelector('.seos-meter__status').textContent = (m.empty && state !== 'empty' ? '· ' + t.empty + ' · ' : '· ') + status;
    }
  }

  window.SeoSchema = window.SeoSchema || {};
  window.SeoSchema.Field = Field;
})();
