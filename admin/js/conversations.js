(function ($) {
    'use strict';

    var currentId = null;
    var currentSessionId = null;
    var isDeleting = false;

    $(document).ready(function () {
        $('.growthai-conversation-item').on('click', function () {
            var id = $(this).data('id');
            loadConversation(id, $(this));
        });

        // Auto-refresh conversation list every 10 seconds
        setInterval(refreshConversationList, 10000);

        // Auto-refresh active conversation every 2s (for live chat).
        // We cannot skip the refresh just because the admin is typing — that
        // would delay the lead's reply from showing up. Instead we preserve
        // input state (value + caret + focus) across the re-render.
        setInterval(function () {
            if (!currentId || isDeleting) return;
            var item = $('.growthai-conversation-item[data-id="' + currentId + '"]');
            if (!item.length) return;

            var liveInput = document.getElementById('growthai-live-input');
            var wasFocused = liveInput ? (document.activeElement === liveInput) : false;
            var preservedValue = liveInput ? liveInput.value : '';
            var preservedStart = (liveInput && wasFocused) ? liveInput.selectionStart : null;
            var preservedEnd   = (liveInput && wasFocused) ? liveInput.selectionEnd   : null;

            loadConversation(currentId, item, function () {
                var newInput = document.getElementById('growthai-live-input');
                if (!newInput) return;
                if (preservedValue) newInput.value = preservedValue;
                if (wasFocused) {
                    newInput.focus();
                    if (preservedStart !== null && preservedEnd !== null) {
                        try { newInput.setSelectionRange(preservedStart, preservedEnd); } catch (e) {}
                    }
                }
            });
        }, 2000);

        $('#growthai-conv-delete').on('click', function () {
            if (!currentId || isDeleting) return;
            if (!confirm('Eliminar esta conversa? Esta acao nao pode ser desfeita.')) return;
            isDeleting = true;

            var btn = $(this);
            btn.prop('disabled', true).text('A eliminar...');

            $.post(growthaiConversations.ajaxUrl, {
                action: 'growthai_delete_conversation',
                nonce: growthaiConversations.nonce,
                id: currentId,
            }, function (response) {
                if (response.success) {
                    $('.growthai-conversation-item[data-id="' + currentId + '"]').remove();
                    $('#growthai-conv-content').hide();
                    $('#growthai-conv-empty').show();
                    currentId = null;
                    currentSessionId = null;
                    isDeleting = false;
                } else {
                    alert(response.data.message || 'Erro ao eliminar.');
                }
                btn.prop('disabled', false).html('<span class="dashicons dashicons-trash" style="font-size:14px;width:14px;height:14px;line-height:20px;"></span> Eliminar');
            });
        });
    });

    function loadConversation(id, item, onLoaded) {
        $('.growthai-conversation-item').removeClass('active');
        item.addClass('active');

        $.post(growthaiConversations.ajaxUrl, {
            action: 'growthai_load_conversation',
            nonce: growthaiConversations.nonce,
            id: id,
        }, function (response) {
            if (!response.success) {
                alert(response.data.message || 'Erro ao carregar conversa.');
                return;
            }

            currentId = response.data.id;
            currentSessionId = response.data.session_id || '';

            $('#growthai-conv-empty').hide();
            $('#growthai-conv-content').show();

            var titleName = response.data.lead_name || ('Conversa #' + response.data.id);
            $('#growthai-conv-title').text(titleName);

            var ipPart = 'IP: ' + (response.data.ip_address || '—');
            if (response.data.country) {
                var flag = response.data.country_flag ? response.data.country_flag + ' ' : '';
                ipPart += ' · ' + flag + response.data.country;
            }
            var tokensText = response.data.tokens_used ? ' • ' + Number(response.data.tokens_used).toLocaleString() + ' tokens' : '';
            var agentText = response.data.agent_name ? ' • ' + response.data.agent_name : '';
            $('#growthai-conv-meta').text(
                ipPart +
                ' • ' + response.data.message_count + ' mensagens' +
                tokensText +
                agentText +
                ' • ' + formatDate(response.data.created_at)
            );

            // Lead info panel
            var leadHtml = '';
            var hasLead = response.data.lead_name || response.data.lead_email || response.data.lead_phone || response.data.lead_company;
            if (hasLead || response.data.meeting_scheduled || response.data.human_requested) {
                leadHtml = '<div class="growthai-conv-lead-panel">';
                if (hasLead) {
                    leadHtml += '<div class="growthai-conv-lead-item"><strong>Lead:</strong> ';
                    var parts = [];
                    if (response.data.lead_name)    parts.push(escapeHtml(response.data.lead_name));
                    if (response.data.lead_email)   parts.push('<a href="mailto:' + escapeHtml(response.data.lead_email) + '">' + escapeHtml(response.data.lead_email) + '</a>');
                    if (response.data.lead_phone)   parts.push(escapeHtml(response.data.lead_phone));
                    if (response.data.lead_company) parts.push(escapeHtml(response.data.lead_company));
                    leadHtml += parts.join(' • ') + '</div>';
                }
                if (response.data.meeting_scheduled) {
                    leadHtml += '<span class="growthai-badge" style="background:#ecfdf5;color:#065f46;">Reuniao agendada</span> ';
                }
                if (response.data.human_requested) {
                    leadHtml += '<span class="growthai-badge" style="background:#fef3c7;color:#92400e;">Pediu contacto humano</span>';
                }
                leadHtml += '</div>';
            }

            var html = leadHtml;
            response.data.messages.forEach(function (msg) {
                var cls = msg.role === 'user' ? 'user' : (msg.role === 'admin' ? 'admin' : 'ai');
                var label = msg.role === 'user' ? 'Visitante' : (msg.role === 'admin' ? (msg.name || 'Atendente') : 'Agente');
                var extraStyle = msg.role === 'admin' ? 'background:#fef3c7;border:1px solid #fde68a;' : '';
                html += '<div class="growthai-conv-msg growthai-conv-msg-' + cls + '">' +
                    '<div class="growthai-conv-msg-label">' + label + ' • ' + formatDate(msg.time) + '</div>' +
                    '<div class="growthai-conv-msg-bubble" style="' + extraStyle + '">' + escapeHtml(msg.content) + '</div>' +
                    '</div>';
            });

            if (response.data.visitor_typing) {
                html += '<div class="growthai-conv-msg growthai-conv-msg-user" id="growthai-typing-visitor">' +
                    '<div class="growthai-conv-msg-label">Visitante</div>' +
                    '<div class="growthai-conv-msg-bubble" style="display:inline-flex;gap:4px;align-items:center;">' +
                        '<span class="growthai-typing-dot"></span>' +
                        '<span class="growthai-typing-dot"></span>' +
                        '<span class="growthai-typing-dot"></span>' +
                    '</div></div>';
            }

            // Preserve the admin's scroll position across polls. Only snap
            // to the latest message when the admin was already pinned to
            // the bottom (within 60px) — otherwise leave their viewport
            // alone so they can scroll up to re-read older context
            // without being yanked back every 2 seconds.
            var $msgs = $('#growthai-conv-messages');
            var el = $msgs.get(0);
            var prevTop = el ? el.scrollTop : 0;
            var prevHeight = el ? el.scrollHeight : 0;
            var atBottom = el
                ? (prevHeight - prevTop - el.clientHeight < 60)
                : true;
            $msgs.html(html);
            if (el) {
                if (atBottom) {
                    el.scrollTop = el.scrollHeight;
                } else {
                    // Keep the same relative position so messages that
                    // were on screen stay on screen.
                    el.scrollTop = prevTop + (el.scrollHeight - prevHeight);
                }
            }

            // Fire a custom event so the Pro addon's handoff JS can append
            // its admin-takeover UI (Reply / End / Enter conversa). The Free
            // plugin intentionally ships zero handoff code — a Pro-active
            // install registers a listener for this event in handoff-admin.js.
            $(document).trigger('growthai:conversation-loaded', [{
                conversationId: id,
                sessionId: currentSessionId,
                data: response.data,
                reload: function (cb) {
                    loadConversation(currentId, $('.growthai-conversation-item[data-id="' + currentId + '"]'), cb);
                }
            }]);

            if (typeof onLoaded === 'function') onLoaded(response.data);
        });
    }

    function refreshConversationList() {
        $.post(growthaiConversations.ajaxUrl, {
            action: 'growthai_list_conversations',
            nonce: growthaiConversations.nonce,
            per_page: 50,
            offset: 0,
        }, function (response) {
            if (!response.success || !response.data.items) return;

            var container = $('.growthai-conversations-items');
            var items = response.data.items;

            // Update total badge
            var totalBadge = $('.growthai-conversations-list-header .growthai-badge');
            if (totalBadge.length) {
                totalBadge.text(response.data.total);
            }

            // Rebuild the list (ordered by most recent)
            var html = '';
            items.forEach(function (conv) {
                var activeClass = currentId === conv.id ? ' active' : '';
                html += '<div class="growthai-conversation-item' + activeClass + '" data-id="' + conv.id + '">';
                html += '<div class="growthai-conversation-item-header">';
                html += '<span class="growthai-conversation-item-name">' + escapeHtml(conv.display_name) + '</span>';
                html += '<span class="growthai-conversation-item-count">' + conv.message_count + ' msgs · ' + Number(conv.tokens_used).toLocaleString() + ' tokens</span>';
                html += '</div>';
                if (conv.agent_label) {
                    html += '<div style="margin-top:2px;"><span class="growthai-badge" style="font-size:9px;background:#e0e7ff;color:#3730a3;">' + escapeHtml(conv.agent_label) + '</span></div>';
                }
                html += '<div class="growthai-conversation-item-meta">';
                html += '<span class="growthai-conversation-item-ip">' + escapeHtml(conv.ip) + '</span>';
                if (conv.location) {
                    html += '<span class="growthai-conversation-item-country">' + escapeHtml(conv.location) + '</span>';
                }
                html += '</div>';
                html += '<div class="growthai-conversation-item-preview">' + escapeHtml(conv.preview) + '</div>';
                html += '<div style="display:flex;align-items:center;gap:6px;margin-top:4px;">';
                html += '<span class="growthai-conversation-item-date">' + escapeHtml(conv.time_ago) + ' atras</span>';
                // Free shows the "human requested" badge informationally —
                // the visitor's `request_human_contact` tool call already
                // flips that column. Live takeover ("Atendimento ativo")
                // is Pro-only and its badge is appended via the
                // `growthai:conversation-list-item` event by the Pro addon.
                if (conv.human_requested) {
                    html += '<span class="growthai-badge" style="font-size:9px;background:#fee2e2;color:#991b1b;">Pediu contacto humano</span>';
                }
                if (!conv.admin_read && (conv.lead_info_collected || conv.human_requested)) {
                    html += '<span style="width:8px;height:8px;background:#4f46e5;border-radius:50%;display:inline-block;" title="Nao lida"></span>';
                }
                html += '</div></div>';
            });

            // Same scroll-preservation contract as the messages panel:
            // the admin should never lose their place in the list just
            // because a background refresh fired.
            var prevListTop = container.scrollTop();
            container.html(html);
            container.scrollTop(prevListTop);

            // Re-bind click events
            container.find('.growthai-conversation-item').on('click', function () {
                var id = $(this).data('id');
                loadConversation(id, $(this));
            });
        });
    }

    function formatDate(dt) {
        if (!dt) return '';
        var d = new Date(dt.replace(' ', 'T'));
        if (isNaN(d.getTime())) return dt;
        return d.toLocaleDateString() + ' ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    }

    function escapeHtml(s) {
        if (!s) return '';
        return s
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/\n/g, '<br>');
    }
})(jQuery);
