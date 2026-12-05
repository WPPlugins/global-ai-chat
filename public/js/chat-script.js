(function () {
    'use strict';

    var config = window.growthaiChat || {};
    // Built-in strings arrive translated from PHP (config.i18n); English fallback.
    function T(k, d) { return (config.i18n && config.i18n[k]) || d; }
    function TH(k, d) { return String(T(k, d)).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }); }
    var STORAGE_KEY = 'growthai_chat';
    var SESSION_KEY = 'growthai_chat_session';
    var CONSENT_KEY = 'growthai_cookie_consent';

    // --- State ---
    var isOpen = false;
    var isTyping = false;
    var responseId = null;
    var messages = [];
    // Session id is only populated once consent is confirmed — otherwise the
    // plugin must not write anything to localStorage (GDPR).
    var sessionId = null;
    var currentAgentId = null;
    var handoffLastIndex = 0;
    var handoffTimer = null;
    var bgPollTimer = null;

    // --- GDPR / cookie consent ---

    /**
     * True when the visitor has explicitly accepted (or an external GDPR
     * system is already managing consent and has granted it).
     */
    function hasConsent() {
        // 1. Our own banner choice stored in localStorage
        try {
            var own = localStorage.getItem(CONSENT_KEY);
            if (own === 'accepted') return true;
            if (own === 'rejected') return false;
        } catch (e) { /* noop */ }

        // 2. If the admin didn't enable our banner, assume any external GDPR
        //    system is already in charge and honour its state.
        var cc = (config.cookieConsent || {});
        if (!cc.bannerEnabled) {
            return externalConsentAccepted();
        }
        return false;
    }

    /**
     * Detects the most common external consent solutions. Returns true when
     * one of them says the visitor has accepted; returns true by default
     * when none are detected (so we don't block on sites without any
     * consent tooling at all and with our own banner disabled).
     */
    function externalConsentAccepted() {
        try {
            // CookieYes
            if (window.CookieYes && typeof window.CookieYes.getConsent === 'function') {
                var y = window.CookieYes.getConsent();
                if (y && (y.functional === true || y.necessary === true)) return true;
            }
            // Cookiebot
            if (window.Cookiebot && window.Cookiebot.consent) {
                return !!window.Cookiebot.consent.preferences;
            }
            // Complianz
            if (window.cmplz_has_consent && typeof window.cmplz_has_consent === 'function') {
                return !!window.cmplz_has_consent('functional');
            }
            // Generic `cookie_consent=accepted` cookie
            if (document.cookie && /(?:^|;\s*)(?:cookie[_-]consent|cookielawinfo-checkbox-necessary)=([^;]+)/i.test(document.cookie)) {
                return true;
            }
        } catch (e) { /* noop */ }
        return true;
    }

    function rememberConsent(value) {
        try {
            localStorage.setItem(CONSENT_KEY, value);
        } catch (e) { /* storage disabled */ }
    }

    function safeSetItem(key, value) {
        if (!hasConsent()) return;
        try { localStorage.setItem(key, value); } catch (e) { /* noop */ }
    }
    function safeGetItem(key) {
        if (!hasConsent()) return null;
        try { return localStorage.getItem(key); } catch (e) { return null; }
    }
    function safeRemoveItem(key) {
        try { localStorage.removeItem(key); } catch (e) { /* noop */ }
    }

    /**
     * Generate a 32-character cryptographically random hex token. Used as
     * the session_id passed to /live-chat/poll, so the secrecy of the
     * token is what gates that endpoint's access. Falls back to
     * Math.random ONLY when the Web Crypto API is unavailable (very old
     * browsers); the fallback path is documented in readme.
     */
    function generateRandomToken() {
        try {
            if (window.crypto && window.crypto.getRandomValues) {
                var bytes = new Uint8Array(16);
                window.crypto.getRandomValues(bytes);
                var hex = '';
                for (var i = 0; i < bytes.length; i++) {
                    hex += (bytes[i] < 16 ? '0' : '') + bytes[i].toString(16);
                }
                return hex;
            }
        } catch (e) { /* fall through */ }
        // Legacy fallback — only fires on browsers without window.crypto.
        return Date.now().toString(36) + Math.random().toString(36).slice(2, 12) + Math.random().toString(36).slice(2, 12);
    }

    function getOrCreateSessionId() {
        if (!hasConsent()) {
            // In-memory only, never persisted.
            return 'gai_ephemeral_' + generateRandomToken();
        }
        try {
            var id = localStorage.getItem(SESSION_KEY);
            if (!id) {
                id = 'gai_' + generateRandomToken();
                localStorage.setItem(SESSION_KEY, id);
            }
            return id;
        } catch (e) {
            return 'gai_' + generateRandomToken();
        }
    }

    // --- DOM References (set after buildDOM) ---
    var btn, overlay, messagesContainer, welcome, form, input, sendBtn, closeBtn, selectorPanel;

    // --- Get active agent config (per-agent overrides or global defaults) ---
    function getAgentConfig(agent) {
        if (!agent) return {};
        return {
            chatColor: agent.chatColor || config.chatColor || '#4f46e5',
            // Prefer the agent's own name in the chat header so each agent
            // is visibly distinct. A per-agent `chatTitle` overrides the name
            // when the admin wants a custom header label; everything else
            // falls back to the global title or a generic default.
            title: agent.chatTitle || agent.name || config.title || T('assistant', 'AI Assistant'),
            welcomeTitle: agent.welcomeTitle || config.welcomeTitle || T('welcomeTitle', 'How can I help you today?'),
            welcomeMessage: agent.welcomeMessage || config.welcomeMessage || T('welcomeMessage', 'Send a message and I will do my best to help you!'),
            icon: agent.icon || config.icon || '',
            buttonColor: agent.buttonColor || config.buttonColor || '#4f46e5',
        };
    }

    function findAgentById(id) {
        if (!config.agents) return null;
        for (var i = 0; i < config.agents.length; i++) {
            if (config.agents[i].id === id) return config.agents[i];
        }
        return null;
    }

    // --- Build DOM dynamically ---
    function buildDOM() {
        var sendIcon = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"></line><polygon points="22 2 15 22 11 13 2 9 22 2"></polygon></svg>';

        var chatColor = (config.chatColor && config.chatColor.length > 0) ? config.chatColor : '#4f46e5';
        var buttonColor = (config.buttonColor && config.buttonColor.length > 0) ? config.buttonColor : '#4f46e5';
        var iconHTML = (config.icon && config.icon.length > 0) ? config.icon : sendIcon;
        var title = (config.title && config.title.length > 0) ? config.title : TH('assistant', 'AI Assistant');
        var welcomeTitle = config.welcomeTitle || T('welcomeTitle', 'How can I help you today?');
        var welcomeMessage = config.welcomeMessage || T('welcomeMessage', 'Send a message and I will do my best to help you!');
        var complianceText = config.complianceText || '';

        // Build agent selector HTML (for multi-agent)
        var selectorHTML = '';
        if (config.multiAgent && config.agents && config.agents.length > 1) {
            selectorHTML = '<div id="growthai-agent-selector" style="display:none;">' +
                '<div style="padding:20px 16px 12px;text-align:center;">' +
                    '<h3 style="margin:0 0 4px;font-size:16px;color:#fff;">' + TH('pickTitle', 'How can we help?') + '</h3>' +
                    '<p style="margin:0;font-size:13px;color:rgba(255,255,255,0.6);">' + TH('pickSubtitle', 'Choose an assistant to start the conversation.') + '</p>' +
                '</div>' +
                '<div style="padding:8px 16px 16px;display:flex;flex-direction:column;gap:8px;flex:1;">';

            for (var i = 0; i < config.agents.length; i++) {
                var ag = config.agents[i];
                var agColor = ag.buttonColor || '#4f46e5';
                selectorHTML += '<button type="button" class="growthai-agent-option" data-agent-id="' + ag.id + '" style="display:flex;align-items:center;gap:12px;padding:12px 14px;border:1px solid #e2e8f0;border-radius:10px;background:#fff;cursor:pointer;text-align:left;transition:all 0.15s;">' +
                    '<span style="width:38px;height:38px;border-radius:10px;background:' + agColor + ';display:flex;align-items:center;justify-content:center;flex-shrink:0;color:#fff;">' +
                        (ag.icon ? '<span style="width:20px;height:20px;display:flex;align-items:center;justify-content:center;">' + ag.icon + '</span>' : '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>') +
                    '</span>' +
                    '<div>' +
                        '<div style="font-size:14px;font-weight:600;color:#1e293b;">' + escapeText(ag.name) + '</div>' +
                        '<div style="font-size:11px;color:#94a3b8;">' + escapeText(ag.typeLabel || ag.type) + '</div>' +
                    '</div>' +
                '</button>';
            }

            selectorHTML += '</div></div>';
        }

        var switchAgentBtn = config.multiAgent
            ? '<button id="growthai-chat-switch-agent" aria-label="' + TH('switchAgent', 'Switch agent') + '" title="' + TH('switchAgent', 'Switch agent') + '" style="display:none;">' +
                '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"/><path d="M12 19l-7-7 7-7"/></svg>' +
              '</button>'
            : '';

        var html = '<div id="growthai-chat-button" aria-label="' + TH('openChat', 'Open chat') + '" style="background-color:' + buttonColor + '">' + iconHTML + '</div>' +
            '<div id="growthai-chat-overlay" style="display:none;">' +
                '<div id="growthai-chat-window">' +
                    '<div id="growthai-chat-header" style="background-color:' + hexToRgba(chatColor, 0.3) + '">' +
                        '<div id="growthai-chat-header-left">' +
                            switchAgentBtn +
                            '<span id="growthai-chat-header-icon">' + iconHTML + '</span>' +
                            '<span id="growthai-chat-header-title">' + title + '</span>' +
                        '</div>' +
                        '<div id="growthai-chat-header-right">' +
                            '<button id="growthai-chat-reset" aria-label="' + TH('newChat', 'New conversation') + '" title="' + TH('newChat', 'New conversation') + '">' +
                                '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/></svg>' +
                            '</button>' +
                            '<button id="growthai-chat-close" aria-label="' + TH('closeChat', 'Close chat') + '">&times;</button>' +
                        '</div>' +
                    '</div>' +
                    selectorHTML +
                    '<div id="growthai-chat-messages"></div>' +
                    '<form id="growthai-chat-form">' +
                        '<div id="growthai-chat-input-wrap">' +
                            '<input type="text" id="growthai-chat-input" name="growthai-chat-message" placeholder="' + TH('placeholder', 'Type your message...') + '" autocomplete="off" autocorrect="on" spellcheck="true" />' +
                            '<button type="submit" id="growthai-chat-send" disabled aria-label="' + TH('send', 'Send') + '" style="background-color:' + chatColor + ';color:#fff;">' + sendIcon + '</button>' +
                        '</div>' +
                    '</form>' +
                    (complianceText ? '<div id="growthai-chat-compliance">' + complianceText + '</div>' : '') +
                    (config.whiteLabel ? '' : '<a id="growthai-chat-footer" href="https://globalai.software/" target="_blank" rel="noopener nofollow"><span class="growthai-chat-footer-brand">Powered by Global AI Chat</span></a>') +
                '</div>' +
            '</div>';

        // Check for shortcode container first
        var shortcodeEl = document.querySelector('[data-growthai-shortcode="1"]');

        if (shortcodeEl) {
            var scAgentId = shortcodeEl.getAttribute('data-growthai-agent');
            if (scAgentId) currentAgentId = parseInt(scAgentId);

            shortcodeEl.innerHTML =
                '<div id="growthai-chat-window" style="display:flex;">' +
                    '<div id="growthai-chat-header" style="background-color:' + hexToRgba(chatColor, 0.3) + '">' +
                        '<div id="growthai-chat-header-left">' +
                            '<span id="growthai-chat-header-icon">' + iconHTML + '</span>' +
                            '<span id="growthai-chat-header-title">' + title + '</span>' +
                        '</div>' +
                        '<div id="growthai-chat-header-right">' +
                            '<button id="growthai-chat-reset" aria-label="' + TH('newChat', 'New conversation') + '" title="' + TH('newChat', 'New conversation') + '">' +
                                '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/></svg>' +
                            '</button>' +
                        '</div>' +
                    '</div>' +
                    '<div id="growthai-chat-messages"></div>' +
                    '<form id="growthai-chat-form">' +
                        '<div id="growthai-chat-input-wrap">' +
                            '<input type="text" id="growthai-chat-input" name="growthai-chat-message" placeholder="' + TH('placeholder', 'Type your message...') + '" autocomplete="off" autocorrect="on" spellcheck="true" />' +
                            '<button type="submit" id="growthai-chat-send" disabled aria-label="' + TH('send', 'Send') + '" style="background-color:' + chatColor + ';color:#fff;">' + sendIcon + '</button>' +
                        '</div>' +
                    '</form>' +
                    (complianceText ? '<div id="growthai-chat-compliance">' + complianceText + '</div>' : '') +
                    (config.whiteLabel ? '' : '<a id="growthai-chat-footer" href="https://globalai.software/" target="_blank" rel="noopener nofollow"><span class="growthai-chat-footer-brand">Powered by Global AI Chat</span></a>') +
                '</div>';

            document.documentElement.style.setProperty('--growthai-chat-color', chatColor);

            messagesContainer = document.getElementById('growthai-chat-messages');
            form = document.getElementById('growthai-chat-form');
            input = document.getElementById('growthai-chat-input');
            sendBtn = document.getElementById('growthai-chat-send');
            btn = null;
            overlay = null;
            closeBtn = null;
            selectorPanel = null;
            isOpen = true;

            return;
        }

        // Floating widget mode
        var container = document.createElement('div');
        container.id = 'growthai-chat-container';
        container.innerHTML = html;
        document.body.appendChild(container);

        document.documentElement.style.setProperty('--growthai-chat-color', chatColor);

        btn = document.getElementById('growthai-chat-button');
        overlay = document.getElementById('growthai-chat-overlay');
        messagesContainer = document.getElementById('growthai-chat-messages');
        form = document.getElementById('growthai-chat-form');
        input = document.getElementById('growthai-chat-input');
        sendBtn = document.getElementById('growthai-chat-send');
        closeBtn = document.getElementById('growthai-chat-close');
        selectorPanel = document.getElementById('growthai-agent-selector');
        welcome = null;

        var hPos = config.iconHorizontal || 'right';
        var vPos = config.iconVertical || 'bottom';
        btn.className = btn.className + ' growthai-pos-' + vPos + '-' + hPos;

        // Advanced widget: custom offset
        var offX = parseInt(config.offsetX) || 20;
        var offY = parseInt(config.offsetY) || 20;
        if (hPos === 'right') { btn.style.right = offX + 'px'; }
        else { btn.style.left = offX + 'px'; }
        if (vPos === 'bottom') { btn.style.bottom = offY + 'px'; }
        else { btn.style.top = offY + 'px'; }

        // Advanced widget: theme
        var theme = config.theme || 'dark';
        if (theme === 'light') {
            container.classList.add('growthai-theme-light');
        }

        // Advanced widget: animation class
        var anim = config.animation || 'fade';
        if (anim !== 'none') {
            overlay.setAttribute('data-animation', anim);
        }

        // For single agent, auto-select it
        if (!config.multiAgent && config.agents && config.agents.length === 1) {
            currentAgentId = config.agents[0].id;
        }
    }

    // --- Cookie consent banner UI ---

    var BANNER_ID = 'growthai-cookie-banner';
    var MODAL_ID  = 'growthai-cookie-modal';

    function showCookieBanner(onAccept, onReject) {
        var cc = config.cookieConsent || {};
        var bg    = cc.bg || '#0f172a';
        var color = cc.textColor || '#ffffff';
        var vert  = cc.vertical || 'bottom';     // top | center | bottom
        var horiz = cc.horizontal || 'center';   // left | center | right

        // Translate the admin's vertical/horizontal choice into CSS anchors.
        var posY = 'bottom:16px;top:auto;transform:none;';
        if (vert === 'top') posY = 'top:16px;bottom:auto;transform:none;';
        else if (vert === 'center') posY = 'top:50%;bottom:auto;transform:translateY(-50%);';

        var posX = 'left:16px;right:16px;margin:0 auto;';
        if (horiz === 'left') posX = 'left:16px;right:auto;margin:0;';
        else if (horiz === 'right') posX = 'right:16px;left:auto;margin:0;';

        // When using center-Y we also need to combine translate with the
        // horizontal-centering translate.
        if (vert === 'center' && horiz === 'center') {
            posY = 'top:50%;bottom:auto;';
            posX = 'left:50%;right:auto;margin:0;';
            // Combine both translates on transform
        }

        var banner = document.createElement('div');
        banner.id = BANNER_ID;
        banner.setAttribute('role', 'dialog');
        banner.setAttribute('aria-live', 'polite');
        banner.setAttribute('aria-label', T('cookieConsent', 'Cookie consent'));
        var transform = '';
        if (vert === 'center' && horiz === 'center') transform = 'transform:translate(-50%,-50%);';
        else if (vert === 'center') transform = 'transform:translateY(-50%);';
        // Admin-controlled width. In px we treat it as a max-width (so the
        // banner shrinks on small screens); in % we apply it as the real
        // width so the admin gets a true percentage of the viewport.
        var widthVal = cc.width || 820;
        var widthUnit = cc.widthUnit || 'px';
        var widthCss = widthUnit === '%'
            ? 'width:' + widthVal + '%;max-width:100%;'
            : 'max-width:' + widthVal + 'px;width:auto;';

        banner.style.cssText =
            'position:fixed;z-index:2147483646;' + posY + posX + transform +
            widthCss + 'padding:16px 18px;box-sizing:border-box;' +
            'background:' + bg + ';color:' + color + ';' +
            'border-radius:12px;box-shadow:0 10px 40px rgba(0,0,0,0.2);' +
            'display:flex;gap:12px;align-items:center;flex-wrap:wrap;' +
            'font:14px/1.45 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;';

        var txt = document.createElement('div');
        txt.style.cssText = 'flex:1;min-width:240px;';
        txt.innerHTML = cc.text || '';
        banner.appendChild(txt);

        var btnStyle = 'padding:8px 14px;border:0;border-radius:8px;cursor:pointer;font:inherit;';

        var detailsBtn = document.createElement('button');
        detailsBtn.type = 'button';
        detailsBtn.textContent = cc.detailsLabel || T('seeCookies', 'See cookies');
        detailsBtn.style.cssText = btnStyle + 'background:transparent;color:' + color + ';border:1px solid ' + color + ';opacity:0.85;';
        detailsBtn.addEventListener('click', showCookieModal);
        banner.appendChild(detailsBtn);

        var rejectBtn = document.createElement('button');
        rejectBtn.type = 'button';
        rejectBtn.textContent = cc.rejectLabel || 'Recusar';
        rejectBtn.style.cssText = btnStyle + 'background:rgba(255,255,255,0.12);color:' + color + ';';
        rejectBtn.addEventListener('click', onReject);
        banner.appendChild(rejectBtn);

        var acceptBtn = document.createElement('button');
        acceptBtn.type = 'button';
        acceptBtn.textContent = cc.acceptLabel || 'Aceitar';
        acceptBtn.style.cssText = btnStyle + 'background:#fff;color:#0f172a;font-weight:600;';
        acceptBtn.addEventListener('click', onAccept);
        banner.appendChild(acceptBtn);

        document.body.appendChild(banner);
    }

    function removeCookieBanner() {
        var b = document.getElementById(BANNER_ID);
        if (b && b.parentNode) b.parentNode.removeChild(b);
        var m = document.getElementById(MODAL_ID);
        if (m && m.parentNode) m.parentNode.removeChild(m);
    }

    function showCookieModal() {
        var existing = document.getElementById(MODAL_ID);
        if (existing) { existing.parentNode.removeChild(existing); return; }

        var cc = config.cookieConsent || {};
        var cookies = cc.cookies || [];

        var overlay = document.createElement('div');
        overlay.id = MODAL_ID;
        overlay.style.cssText =
            'position:fixed;inset:0;z-index:2147483647;' +
            'background:rgba(0,0,0,0.55);display:flex;align-items:center;justify-content:center;padding:20px;';

        var modal = document.createElement('div');
        modal.style.cssText =
            'background:#fff;color:#0f172a;border-radius:12px;max-width:720px;width:100%;max-height:80vh;' +
            'overflow:auto;padding:20px 24px;box-shadow:0 20px 60px rgba(0,0,0,0.3);' +
            'font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;';

        var closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.textContent = '×';
        closeBtn.setAttribute('aria-label', T('close', 'Close'));
        closeBtn.style.cssText =
            'float:right;background:transparent;border:0;font-size:28px;line-height:1;cursor:pointer;color:#64748b;';
        closeBtn.addEventListener('click', function () {
            if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
        });
        modal.appendChild(closeBtn);

        var title = document.createElement('h3');
        title.textContent = T('cookiesTitle', 'Cookies used by the chat');
        title.style.cssText = 'margin:0 0 6px;font-size:18px;';
        modal.appendChild(title);

        var sub = document.createElement('p');
        sub.textContent = T('cookiesSub', 'Full list of the items the chat stores in your browser and what they are for.');
        sub.style.cssText = 'margin:0 0 16px;color:#64748b;font-size:13px;';
        modal.appendChild(sub);

        cookies.forEach(function (c) {
            var row = document.createElement('div');
            row.style.cssText =
                'padding:12px 14px;margin-bottom:10px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;';
            var head = document.createElement('div');
            head.style.cssText = 'display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;gap:8px;flex-wrap:wrap;';
            var nameEl = document.createElement('code');
            nameEl.textContent = c.name;
            nameEl.style.cssText = 'font-size:12px;color:#0f172a;background:#e2e8f0;padding:2px 6px;border-radius:4px;';
            head.appendChild(nameEl);
            var purposeEl = document.createElement('span');
            purposeEl.textContent = c.purpose === 'strictly_necessary' ? T('essential', 'Essential') : T('functional', 'Functional');
            purposeEl.style.cssText = 'font-size:11px;color:#475569;';
            head.appendChild(purposeEl);
            row.appendChild(head);

            var lbl = document.createElement('div');
            lbl.textContent = c.label;
            lbl.style.cssText = 'font-weight:600;margin-bottom:2px;';
            row.appendChild(lbl);

            var desc = document.createElement('div');
            desc.textContent = c.desc;
            desc.style.cssText = 'color:#475569;font-size:13px;';
            row.appendChild(desc);

            var meta = document.createElement('div');
            meta.textContent = c.storage + ' · ' + c.duration;
            meta.style.cssText = 'color:#94a3b8;font-size:11px;margin-top:6px;';
            row.appendChild(meta);

            modal.appendChild(row);
        });

        overlay.appendChild(modal);
        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) overlay.parentNode.removeChild(overlay);
        });
        document.body.appendChild(overlay);
    }

    var initialized = false;

    function init() {
        if (initialized) return;
        initialized = true;

        // GDPR gate: if the admin turned our banner on and the visitor has
        // not yet responded, render the banner and defer the chat until
        // they accept. If they explicitly rejected, we keep the banner off
        // but show nothing (the chat stays hidden, no storage is written).
        var cc = config.cookieConsent || {};
        var rawConsent = null;
        try { rawConsent = localStorage.getItem(CONSENT_KEY); } catch (e) { rawConsent = null; }

        if (cc.bannerEnabled && rawConsent !== 'accepted' && rawConsent !== 'rejected') {
            showCookieBanner(function onAccepted() {
                rememberConsent('accepted');
                removeCookieBanner();
                sessionId = getOrCreateSessionId();
                bootChat();
            }, function onRejected() {
                rememberConsent('rejected');
                removeCookieBanner();
                // Nothing else — the chat never initialises.
            });
            return;
        }
        if (cc.bannerEnabled && rawConsent === 'rejected') {
            // Consent explicitly denied — chat stays off.
            return;
        }

        sessionId = getOrCreateSessionId();
        bootChat();
    }

    function bootChat() {
        try {
            buildDOM();
            restoreSession();

            if (btn) {
                btn.addEventListener('click', toggleChat);
            }
            if (overlay) {
                overlay.addEventListener('click', function (e) {
                    if (e.target === overlay) closeChat();
                });
            }
            if (closeBtn) {
                closeBtn.addEventListener('click', closeChat);
            }

            // Agent selector click handlers
            if (selectorPanel) {
                var agentBtns = selectorPanel.querySelectorAll('.growthai-agent-option');
                for (var i = 0; i < agentBtns.length; i++) {
                    agentBtns[i].addEventListener('click', function () {
                        var agId = parseInt(this.getAttribute('data-agent-id'));
                        selectAgent(agId);
                    });
                    // Hover effect
                    agentBtns[i].addEventListener('mouseenter', function () {
                        this.style.borderColor = '#4f46e5';
                        this.style.background = '#f8fafc';
                    });
                    agentBtns[i].addEventListener('mouseleave', function () {
                        this.style.borderColor = '#e2e8f0';
                        this.style.background = '#fff';
                    });
                }
            }

            document.getElementById('growthai-chat-reset').addEventListener('click', resetChat);
            var switchBtn = document.getElementById('growthai-chat-switch-agent');
            if (switchBtn) {
                switchBtn.addEventListener('click', function () {
                    // Non-destructive back: just re-open the selector. The
                    // current conversation stays intact; selectAgent() only
                    // clears it if the visitor picks a DIFFERENT agent.
                    showAgentSelector();
                });
            }
            form.addEventListener('submit', handleSubmit);
            input.addEventListener('input', updateSendButton);
            input.addEventListener('input', maybePostVisitorTyping);
            input.addEventListener('focus', function () { form.classList.add('growthai-focused'); });
            input.addEventListener('blur', function () { form.classList.remove('growthai-focused'); });

            updateSendButton();

            if (!btn) {
                sendWelcomeMessages();
            }

            // Live chat poll: runs every 2 seconds via admin-ajax.php
            setInterval(function () {
                if (!sessionId || !config.ajaxUrl) return;
                var fd = new FormData();
                fd.append('action', 'growthai_live_poll');
                fd.append('session_id', sessionId);
                fd.append('last_index', handoffLastIndex);
                if (config.nonce) fd.append('nonce', config.nonce);
                var x = new XMLHttpRequest();
                x.open('POST', config.ajaxUrl, true);
                x.onload = function () {
                    if (x.status !== 200) return;
                    try { var r = JSON.parse(x.responseText); } catch (e) { return; }
                    if (!r.success) return;
                    var d = r.data;
                    if (d.total_count) handoffLastIndex = d.total_count;
                    if (d.messages && d.messages.length > 0 && messagesContainer) {
                        d.messages.forEach(function (m) {
                            var key = m.content + '|' + m.index;
                            if (adminMsgsSeen[key]) return;
                            adminMsgsSeen[key] = true;
                            appendAdminMessage(m.content, m.name);
                            messages.push({ text: m.content, isUser: false, isAdmin: true, name: m.name });
                        });
                        saveSession();
                    }
                    if (d.handoff) inHandoff = true;
                    if (!d.handoff && inHandoff) {
                        inHandoff = false;
                        if (messagesContainer) {
                            appendMessageDOM(T('attendantLeft', 'The attendant has left. The AI is back.'), false);
                            messages.push({ text: T('attendantLeft', 'The attendant has left. The AI is back.'), isUser: false });
                            saveSession();
                        }
                    }
                    setAdminTypingIndicator(!!d.admin_typing && d.handoff);
                };
                x.send(fd);
            }, 2000);

            // --- Typing indicator (visitor -> admin signal; render admin->visitor) ---
            var lastTypingSent = 0;
            function maybePostVisitorTyping() {
                if (!sessionId || !config.ajaxUrl) return;
                var val = (input && input.value ? input.value : '').trim();
                if (!val) return;
                var now = Date.now();
                if (now - lastTypingSent < 1500) return;
                lastTypingSent = now;
                var fd = new FormData();
                fd.append('action', 'growthai_live_typing');
                fd.append('session_id', sessionId);
                if (config.nonce) fd.append('nonce', config.nonce);
                var x = new XMLHttpRequest();
                x.open('POST', config.ajaxUrl, true);
                x.send(fd);
            }

            function setAdminTypingIndicator(visible) {
                if (!messagesContainer) return;
                var existing = document.getElementById('growthai-admin-typing');
                if (visible) {
                    if (existing) return;
                    var wrap = document.createElement('div');
                    wrap.id = 'growthai-admin-typing';
                    wrap.className = 'growthai-typing';
                    wrap.innerHTML =
                        '<div class="growthai-typing-bubble">' +
                            '<span class="growthai-typing-dot"></span>' +
                            '<span class="growthai-typing-dot"></span>' +
                            '<span class="growthai-typing-dot"></span>' +
                        '</div>';
                    messagesContainer.appendChild(wrap);
                    messagesContainer.scrollTop = messagesContainer.scrollHeight;
                } else if (existing) {
                    existing.parentNode.removeChild(existing);
                }
            }

            // Advanced widget: auto-open after delay
            if (btn && config.autoOpenDelay > 0) {
                setTimeout(function () {
                    if (!isOpen) openChat();
                }, config.autoOpenDelay * 1000);
            }

            // Attention bubble on the launcher icon — fed by the welcome TITLE
            // (per-agent override or global). Appears after a short delay,
            // dismissible, and opens the chat on click.
            var proText = config._activeWelcomeTitle || config.welcomeTitle || '';
            if (btn && proText && !isOpen) {
                var proDelay = (config.proactiveDelay || 5) * 1000;
                setTimeout(function () {
                    if (isOpen) return;
                    var txt = config._activeWelcomeTitle || config.welcomeTitle || '';
                    if (!txt) return;
                    var bubble = document.createElement('div');
                    bubble.id = 'growthai-proactive-bubble';
                    bubble.innerHTML = '<span>' + escapeText(txt) + '</span><button type="button" aria-label="' + TH('close', 'Close') + '">&times;</button>';
                    btn.parentNode.appendChild(bubble);
                    // Position near the button
                    var hPos = config.iconHorizontal || 'right';
                    bubble.className = 'growthai-proactive growthai-proactive-' + hPos;
                    bubble.querySelector('button').addEventListener('click', function (ev) {
                        ev.stopPropagation();
                        bubble.remove();
                    });
                    bubble.addEventListener('click', function () {
                        bubble.remove();
                        if (!isOpen) openChat();
                    });
                }, proDelay);
            }
        } catch (e) {
            console.error('Global AI Chat init error:', e);
        }
    }

    // --- Agent Selection ---
    function selectAgent(agentId) {
        // Re-picking the SAME agent that's already open: just return to it.
        var isSameAgent = currentAgentId === agentId && messages.length > 0;

        // Persist the OUTGOING agent's thread before switching away, so every
        // agent keeps its own conversation (restored when picked again).
        if (config.multiAgent && currentAgentId && currentAgentId !== agentId) {
            saveSession();
        }

        currentAgentId = agentId;
        applyAgentTheme(agentId);

        // Hide selector, show chat (and reveal the "trocar agente" header button)
        hideAgentSelector();

        // Save selected agent (respects GDPR consent)
        safeSetItem(STORAGE_KEY + '_agent', String(agentId));

        if (isSameAgent) {
            // Same agent — keep the thread, just scroll to the latest message.
            if (messagesContainer) {
                setTimeout(function () {
                    messagesContainer.scrollTop = messagesContainer.scrollHeight;
                }, 0);
            }
            input.focus();
            return;
        }

        // Switch to THIS agent's own thread: restore it if it exists, else
        // start fresh with its own session_id (keeps each agent's backend
        // conversation separate). Nothing is wiped — the other agent's thread
        // was just saved above and stays in storage.
        messages = [];
        responseId = null;
        welcomeSent = false;
        messagesContainer.innerHTML = '';

        var t = config.multiAgent ? loadThread(agentId) : null;
        if (t && t.messages.length > 0) {
            messages = t.messages;
            responseId = t.responseId;
            if (t.sessionId) sessionId = t.sessionId;
            welcomeSent = true;
            handoffLastIndex = messages.length;
            renderThread();
        } else {
            if (config.multiAgent) {
                sessionId = 'gai_' + generateRandomToken();
                handoffLastIndex = 0;
            }
            sendWelcomeMessages();
        }
        input.focus();
    }

    function showAgentSelector() {
        if (selectorPanel) {
            selectorPanel.style.display = 'flex';
            messagesContainer.style.display = 'none';
            form.style.display = 'none';
            var sbtn = document.getElementById('growthai-chat-switch-agent');
            if (sbtn) sbtn.style.display = 'none';
        }
    }

    function hideAgentSelector() {
        if (selectorPanel) selectorPanel.style.display = 'none';
        if (messagesContainer) messagesContainer.style.display = '';
        if (form) form.style.display = '';
        var sbtn = document.getElementById('growthai-chat-switch-agent');
        if (sbtn && config.multiAgent) sbtn.style.display = '';
    }

    // --- Session Storage (per-agent threads when multi-agent) ---

    // Storage key for an agent's conversation. Multi-agent installs keep one
    // thread per agent so switching agents never loses a chat; single-agent
    // installs keep the legacy single key untouched (backward-compatible).
    function threadKey(agentId) {
        return (config.multiAgent && agentId)
            ? STORAGE_KEY + '_a' + agentId
            : STORAGE_KEY;
    }

    function loadThread(agentId) {
        try {
            var raw = localStorage.getItem(threadKey(agentId));
            if (!raw) return null;
            var d = JSON.parse(raw);
            return {
                messages: d.messages || [],
                responseId: d.responseId || null,
                sessionId: d.sessionId || null,
                agentId: d.agentId || agentId,
            };
        } catch (e) { return null; }
    }

    // Apply an agent's header (title/icon/colour) + welcome copy.
    function applyAgentTheme(agentId) {
        var agent = findAgentById(agentId);
        if (!agent) return;
        var ac = getAgentConfig(agent);
        var titleEl = document.getElementById('growthai-chat-header-title');
        var headerEl = document.getElementById('growthai-chat-header');
        var iconEl = document.getElementById('growthai-chat-header-icon');
        if (titleEl) titleEl.textContent = ac.title;
        if (iconEl && agent.icon) iconEl.innerHTML = agent.icon;
        if (headerEl) headerEl.style.backgroundColor = hexToRgba(ac.chatColor, 0.3);
        if (sendBtn) sendBtn.style.backgroundColor = ac.chatColor;
        document.documentElement.style.setProperty('--growthai-chat-color', ac.chatColor);
        config._activeWelcomeTitle = ac.welcomeTitle;
        config._activeWelcomeMessage = ac.welcomeMessage;
    }

    // Re-render the in-memory `messages` array into the DOM (restored thread).
    function renderThread() {
        messages.forEach(function (msg) {
            if (msg.isAdmin) {
                appendAdminMessage(msg.text, msg.name);
            } else if (!msg.isUser) {
                splitIntoChunks(msg.text, 120).forEach(function (chunk) {
                    appendMessageDOM(chunk, false, false);
                });
            } else {
                appendMessageDOM(msg.text, true, false);
            }
        });
        if (messagesContainer) {
            setTimeout(function () {
                messagesContainer.scrollTop = messagesContainer.scrollHeight;
            }, 0);
        }
    }

    function saveSession() {
        if (!hasConsent()) return;
        try {
            localStorage.setItem(threadKey(currentAgentId), JSON.stringify({
                messages: messages,
                responseId: responseId,
                sessionId: sessionId,
                agentId: currentAgentId,
            }));
            // Remember the last active agent so boot restores the right thread.
            if (config.multiAgent && currentAgentId) {
                localStorage.setItem(STORAGE_KEY + '_agent', String(currentAgentId));
            }
        } catch (e) {}
    }

    function restoreSession() {
        if (!hasConsent()) return;
        try {
            // Which agent's thread to restore on boot. Single-agent: the one
            // already auto-selected in buildDOM. Multi-agent: the last one the
            // visitor used (if any) — otherwise the selector shows on open.
            var agentId = currentAgentId;
            if (config.multiAgent) {
                var savedAgent = localStorage.getItem(STORAGE_KEY + '_agent');
                agentId = savedAgent ? parseInt(savedAgent) : null;
                if (!agentId) return;
            }

            var t = loadThread(agentId);
            if (!t) return;

            messages = t.messages;
            responseId = t.responseId;
            if (t.sessionId) sessionId = t.sessionId;

            if (config.multiAgent) {
                currentAgentId = agentId;
                applyAgentTheme(agentId);
            } else if (t.agentId) {
                currentAgentId = t.agentId;
                applyAgentTheme(t.agentId);
            }

            if (messages.length > 0) {
                welcomeSent = true;
                handoffLastIndex = messages.length;
                renderThread();
            }
        } catch (e) {}
    }

    // --- Chat Toggle ---
    function toggleChat() {
        if (isOpen) {
            closeChat();
        } else {
            openChat();
        }
    }

    var welcomeSent = false;

    function openChat() {
        isOpen = true;
        overlay.style.display = 'flex';
        overlay.offsetHeight;
        overlay.classList.add('growthai-visible');
        btn.classList.add('growthai-open');

        // Multi-agent: show selector if no agent chosen yet and no history
        if (config.multiAgent && !currentAgentId && messages.length === 0) {
            showAgentSelector();
            return;
        }

        // An agent is already selected or it's single-agent mode — reveal the
        // "trocar agente" button (no-op for single-agent) and ensure the chat
        // view is visible.
        var sbtn = document.getElementById('growthai-chat-switch-agent');
        if (sbtn && config.multiAgent && currentAgentId) sbtn.style.display = '';

        input.focus();

        if (!welcomeSent && messages.length === 0) {
            welcomeSent = true;
            sendWelcomeMessages();
        }

        // Jump straight to the latest message when the widget is (re)opened,
        // so returning visitors don't land at the top of a long thread.
        if (messagesContainer) {
            setTimeout(function () {
                messagesContainer.scrollTop = messagesContainer.scrollHeight;
            }, 0);
        }

        // Background REST-poll intentionally disabled: the 2s admin-ajax
        // poll (above) already covers both logged-in and anonymous visitors.
        // Running both loops concurrently caused an "encerrou"-loop race when
        // the two endpoints returned slightly different snapshots of
        // handoff_active.
    }

    function sendWelcomeMessages() {
        // Never send welcome if there are already messages (restored session)
        if (messages.length > 0) { welcomeSent = true; return; }

        // The welcome TITLE drives the attention bubble on the launcher icon;
        // the chat opens with the welcome MESSAGE as the first message.
        var wMessage = config._activeWelcomeMessage || config.welcomeMessage || T('welcomeMessage', 'Send a message and I will do my best to help you!');

        showTyping();
        setTimeout(function () {
            hideTyping();
            messages.push({ text: wMessage, isUser: false });
            appendMessageDOM(wMessage, false);
            saveSession();
        }, 600);
    }

    function resetChat() {
        // Clear only the CURRENT agent's thread (multi-agent) or the single
        // thread (single-agent). Other agents' conversations stay intact.
        try { localStorage.removeItem(threadKey(currentAgentId)); } catch (e) {}
        messages = [];
        responseId = null;
        welcomeSent = false;
        handoffLastIndex = 0;
        if (messagesContainer) messagesContainer.innerHTML = '';

        // Multi-agent: forget the last agent and go back to the selector.
        if (config.multiAgent && selectorPanel) {
            try { localStorage.removeItem(STORAGE_KEY + '_agent'); } catch (e) {}
            currentAgentId = null;
            showAgentSelector();
            return;
        }

        // Single-agent: reset the shared session and re-welcome.
        try { localStorage.removeItem(SESSION_KEY); } catch (e) {}
        sessionId = getOrCreateSessionId();
        sendWelcomeMessages();
    }

    function closeChat() {
        isOpen = false;
        overlay.classList.remove('growthai-visible');
        btn.classList.remove('growthai-open');
        setTimeout(function () {
            overlay.style.display = 'none';
        }, 200);
    }

    function startBackgroundPoll() {
        if (bgPollTimer) return;
        pollForAdminMessages();
        bgPollTimer = setInterval(pollForAdminMessages, 2000);
    }

    function stopBackgroundPoll() {
        if (bgPollTimer) {
            clearInterval(bgPollTimer);
            bgPollTimer = null;
        }
    }

    // --- Messages ---
    function getAgentName() {
        if (currentAgentId && config.agents) {
            for (var i = 0; i < config.agents.length; i++) {
                if (config.agents[i].id === currentAgentId) return config.agents[i].name;
            }
        }
        return config.title || T('assistant', 'AI Assistant');
    }

    function appendMessageDOM(text, isUser, animate) {
        var msgDiv = document.createElement('div');
        msgDiv.className = 'growthai-msg ' + (isUser ? 'growthai-msg-user' : 'growthai-msg-ai');
        if (animate !== false) {
            msgDiv.style.animation = 'growthai-fade-in 0.3s ease-out';
        }

        var bubble = document.createElement('div');
        bubble.className = 'growthai-msg-bubble';

        if (isUser) {
            bubble.style.backgroundColor = config.chatColor || '#4f46e5';
            bubble.textContent = text;
        } else {
            bubble.setAttribute('data-agent', getAgentName());
            bubble.style.whiteSpace = 'pre-wrap'; // honour multi-line welcome message
            bubble.innerHTML = sanitizeHTML(text);
        }

        msgDiv.appendChild(bubble);
        messagesContainer.appendChild(msgDiv);
        scrollToBottom();
    }

    function showTyping() {
        isTyping = true;
        var typing = document.createElement('div');
        typing.className = 'growthai-typing';
        typing.id = 'growthai-typing-indicator';

        var bubble = document.createElement('div');
        bubble.className = 'growthai-typing-bubble';

        for (var i = 0; i < 3; i++) {
            var dot = document.createElement('div');
            dot.className = 'growthai-typing-dot';
            bubble.appendChild(dot);
        }

        typing.appendChild(bubble);
        messagesContainer.appendChild(typing);
        scrollToBottom();

        sendBtn.innerHTML = '<div class="growthai-spinner"></div>';
    }

    function hideTyping() {
        isTyping = false;
        var typing = document.getElementById('growthai-typing-indicator');
        if (typing) typing.remove();

        sendBtn.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"></line><polygon points="22 2 15 22 11 13 2 9 22 2"></polygon></svg>';
    }

    function scrollToBottom() {
        messagesContainer.scrollTop = messagesContainer.scrollHeight;
    }

    // --- Chunked Delivery (human-like typing) ---
    function splitIntoChunks(text, maxLen) {
        maxLen = maxLen || 120;
        if (text.length <= maxLen) return [text];

        var chunks = [];
        var remaining = text;

        while (remaining.length > 0) {
            if (remaining.length <= maxLen) {
                chunks.push(remaining);
                break;
            }

            var slice = remaining.substring(0, maxLen);
            // Find the best cut point: sentence end (. ! ?) then comma, then space
            var cut = -1;
            var lastDot = Math.max(slice.lastIndexOf('. '), slice.lastIndexOf('! '), slice.lastIndexOf('? '), slice.lastIndexOf('.\n'));
            if (lastDot > maxLen * 0.3) {
                cut = lastDot + 1;
            } else {
                var lastComma = slice.lastIndexOf(', ');
                if (lastComma > maxLen * 0.4) {
                    cut = lastComma + 1;
                } else {
                    var lastSpace = slice.lastIndexOf(' ');
                    if (lastSpace > maxLen * 0.5) {
                        cut = lastSpace;
                    } else {
                        cut = maxLen;
                    }
                }
            }

            chunks.push(remaining.substring(0, cut).trim());
            remaining = remaining.substring(cut).trim();
        }

        return chunks;
    }

    function deliverChunks(chunks, index) {
        if (index >= chunks.length) {
            isTyping = false;
            updateSendButton();
            return;
        }

        showTyping();
        var delay = 400 + Math.min(chunks[index].length * 8, 1200);

        setTimeout(function () {
            hideTyping();
            appendMessageDOM(chunks[index], false);
            deliverChunks(chunks, index + 1);
        }, delay);
    }

    // --- Send Message ---
    function handleSubmit(e) {
        e.preventDefault();
        var text = input.value.trim();
        if (!text || isTyping) return;

        messages.push({ text: text, isUser: true });
        appendMessageDOM(text, true);
        input.value = '';
        updateSendButton();

        showTyping();

        var body = { message: text, session_id: sessionId };
        // Tell the server which agent should answer. Free single-agent installs
        // ignore this field; Pro's `global_ai_chat_resolve_request_agent` filter
        // uses it to pick the right agent's prompt/tools. Without it the server
        // falls back to the default agent and every agent sounds the same.
        if (currentAgentId) {
            body.agent_id = currentAgentId;
        }
        if (responseId) {
            body.previous_response_id = responseId;
        }
        // Send last seen index for handoff sync
        if (handoffLastIndex > 0) {
            body.last_seen_index = handoffLastIndex;
        }
        // Auto multi-language: send browser language
        var browserLang = navigator.language || navigator.userLanguage || '';
        if (browserLang) {
            body.visitor_lang = browserLang;
        }

        fetch(config.restUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce': config.nonce,
            },
            body: JSON.stringify(body),
        })
            .then(function (res) {
                return res.json().then(function (data) {
                    return { ok: res.ok, data: data };
                });
            })
            .then(function (result) {
                hideTyping();

                if (!result.ok) {
                    var errorMsg = result.data.message || T('processError', 'Error processing the message. Please try again.');
                    messages.push({ text: errorMsg, isUser: false });
                    appendMessageDOM(errorMsg, false);
                    saveSession();
                } else {
                    // Live chat handoff: show admin messages instead of AI response
                    if (result.data.handoff) {
                        inHandoff = true;
                        handoffLastIndex = result.data.msg_count || handoffLastIndex;
                        if (result.data.admin_messages && result.data.admin_messages.length > 0) {
                            result.data.admin_messages.forEach(function (m) {
                                appendAdminMessage(m.content, m.name);
                                messages.push({ text: m.content, isUser: false, isAdmin: true, name: m.name });
                            });
                        }
                        saveSession();
                        return;
                    }

                    var aiText = result.data.response;
                    responseId = result.data.response_id || responseId;

                    // Normal AI response — split into human-like chunks
                    var chunks = splitIntoChunks(aiText, 120);
                    if (chunks.length <= 1) {
                        messages.push({ text: aiText, isUser: false });
                        appendMessageDOM(aiText, false);
                        saveSession();
                    } else {
                        messages.push({ text: aiText, isUser: false });
                        saveSession();
                        deliverChunks(chunks, 0);
                    }
                }
            })
            .catch(function () {
                hideTyping();
                var errorMsg = T('networkError', 'Connection error. Check your internet and try again.');
                messages.push({ text: errorMsg, isUser: false });
                appendMessageDOM(errorMsg, false);
                saveSession();
            });

        saveSession();
    }

    function updateSendButton() {
        sendBtn.disabled = input.value.trim() === '' || isTyping;
    }

    // --- Utilities ---
    function hexToRgba(hex, alpha) {
        if (!hex || hex.charAt(0) !== '#') return 'rgba(79,70,229,' + alpha + ')';
        var r = parseInt(hex.slice(1, 3), 16);
        var g = parseInt(hex.slice(3, 5), 16);
        var b = parseInt(hex.slice(5, 7), 16);
        return 'rgba(' + r + ', ' + g + ', ' + b + ', ' + alpha + ')';
    }

    function sanitizeHTML(str) {
        var div = document.createElement('div');
        div.textContent = str;
        var text = div.innerHTML;
        text = text.replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>');
        text = text.replace(/\n/g, '<br>');
        return text;
    }

    // --- Live Chat: simple 2s poll for admin messages ---
    var inHandoff = false;
    var adminMsgsSeen = {}; // track by content+time to avoid duplicates

    function appendAdminMessage(text, name) {
        var msgDiv = document.createElement('div');
        msgDiv.className = 'growthai-msg growthai-msg-admin';
        msgDiv.style.animation = 'growthai-fade-in 0.3s ease-out';
        var bubble = document.createElement('div');
        bubble.className = 'growthai-msg-bubble growthai-msg-bubble-admin';
        // Per-message attendant name → label (history of who said what).
        // Empty falls back to the translated "Attendant" label.
        bubble.setAttribute('data-attendant', (name && String(name).trim()) ? String(name) : T('attendant', 'Attendant'));
        bubble.innerHTML = sanitizeHTML(text);
        msgDiv.appendChild(bubble);
        messagesContainer.appendChild(msgDiv);
        scrollToBottom();
    }

    function pollForAdminMessages() {
        if (!sessionId) return;

        // Build poll URL — use config.pollUrl if available, otherwise derive from restUrl
        var base = config.pollUrl || '';
        if (!base && config.restUrl) {
            var i = config.restUrl.indexOf('/growthai/v1/');
            if (i !== -1) base = config.restUrl.substring(0, i) + '/growthai/v1/live-chat/poll';
        }
        if (!base) return;

        var url = base;
        url += (url.indexOf('?') !== -1 ? '&' : '?');
        url += 'session_id=' + encodeURIComponent(sessionId);
        url += '&last_index=' + handoffLastIndex;
        url += '&_=' + Date.now(); // bypass page caches

        var xhr = new XMLHttpRequest();
        xhr.open('GET', url, true);
        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4 || xhr.status !== 200) return;
            try {
                var data = JSON.parse(xhr.responseText);
            } catch (e) { return; }

            // Update index
            if (data.total_count) handoffLastIndex = data.total_count;

            // Show new admin messages (deduplicate)
            if (data.messages && data.messages.length > 0) {
                data.messages.forEach(function (m) {
                    var key = m.content + '|' + (m.time || m.index);
                    if (adminMsgsSeen[key]) return;
                    adminMsgsSeen[key] = true;
                    appendAdminMessage(m.content, m.name);
                    messages.push({ text: m.content, isUser: false, isAdmin: true, name: m.name });
                });
                saveSession();
            }

            // Handoff ended
            if (!data.handoff && inHandoff) {
                inHandoff = false;
                appendMessageDOM(T('attendantLeft', 'The attendant has left. The AI is back.'), false);
                messages.push({ text: T('attendantLeft', 'The attendant has left. The AI is back.'), isUser: false });
                saveSession();
            }
            if (data.handoff) inHandoff = true;
        };
        xhr.send();
    }

    function escapeText(str) {
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    // --- Start ---
    function tryInit() {
        if (document.body) {
            init();
        } else {
            setTimeout(tryInit, 50);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
        setTimeout(tryInit, 500);
    } else {
        tryInit();
    }
})();
