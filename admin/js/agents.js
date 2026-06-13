(function ($) {
    'use strict';

    $(document).ready(function () {

        // ── Save agent ──
        $('#growthai-agent-save').on('click', function () {
            var btn = $(this);
            var form = $('#growthai-agent-form');
            var agentId = form.data('agent-id');
            var msgEl = $('#growthai-agent-msg');

            var tab = form.data('tab') || 'config';
            var fields = {};

            if (tab === 'config') {
                fields = {
                    name: $('#agent-name').val() || '',
                    type: $('#agent-type').val() || 'support',
                    model: $('#agent-model').val() || 'gpt-4o-mini',
                    display_mode: $('#agent-display-mode').val() || 'widget',
                    status: $('#agent-status').val() || 'active',
                    chat_enabled: $('#agent-chat-enabled').is(':checked') ? '1' : '0',
                };
                if (!fields.name.trim()) {
                    msgEl.html('<div class="notice notice-error" style="margin:0;"><p>O nome do agente e obrigatorio.</p></div>').show();
                    return;
                }
                // Let Pro/extensions contribute extra config-tab fields (e.g.
                // the auto-sync checkboxes rendered by the Pro addon) so they
                // persist. Free owns the fields above; add-ons merge the rest.
                var configExtras = $(document).triggerHandler('growthai:collect-agent-fields', [tab]) || {};
                $.extend(fields, configExtras);
            } else if (tab === 'prompt') {
                fields = { prompt: $('#agent-prompt').val() || '' };
            } else if (tab === 'kb') {
                fields = {
                    auto_update_indexed: $('#agent-auto-update-indexed').is(':checked') ? '1' : '0',
                };
            } else if (tab === 'leads') {
                fields = {
                    lead_enabled: $('#agent-lead-enabled').is(':checked') ? '1' : '0',
                    lead_fields: collectDynamicList('#agent-lead-fields-list'),
                };
                // Let Pro/extensions add their own fields to the leads tab
                // (push_triggers, email_triggers, summary_email, etc.) by
                // merging whatever the collect-agent-fields event returns
                // for this tab. Free only owns lead_enabled + lead_fields;
                // every other Leads-tab field is contributed by add-ons.
                var leadsExtras = $(document).triggerHandler('growthai:collect-agent-fields', [tab]) || {};
                $.extend(fields, leadsExtras);
            } else {
                // Unknown tab — let extensions (third-party / future hooks)
                // populate via the global_ai_chat_agent_save_fields filter
                // if they need to. Free ships only the four tabs above.
                fields = $(document).triggerHandler('growthai:collect-agent-fields', [tab]) || {};
            }

            btn.prop('disabled', true).text('A guardar...');
            msgEl.hide();

            $.post(growthaiAgents.ajaxUrl, {
                action: 'growthai_agent_save',
                nonce: growthaiAgents.nonce,
                agent_id: agentId,
                tab: tab,
                fields: fields,
            }, function (response) {
                btn.prop('disabled', false).text(agentId === 'new' ? 'Criar Agente' : 'Guardar');
                if (response.success) {
                    msgEl.html('<div class="notice notice-success" style="margin:0;"><p>' + response.data.message + '</p></div>').show();
                    if (response.data.redirect) {
                        window.location.href = response.data.redirect;
                    }
                } else {
                    msgEl.html('<div class="notice notice-error" style="margin:0;"><p>' + (response.data.message || 'Erro') + '</p></div>').show();
                }
            }).fail(function () {
                btn.prop('disabled', false).text('Guardar');
                msgEl.html('<div class="notice notice-error" style="margin:0;"><p>Erro de rede.</p></div>').show();
            });
        });

        // ── Collect dynamic list rows ──
        function collectDynamicList(selector) {
            var items = [];
            $(selector).find('.growthai-dynamic-row').each(function () {
                var row = $(this);
                items.push({
                    key: row.find('.agent-dynamic-key').val() || '',
                    label: row.find('.agent-dynamic-label').val() || '',
                    enabled: row.find('.agent-dynamic-enabled').is(':checked') ? 1 : 0,
                    builtin: row.find('.agent-dynamic-builtin').val() === '1' ? 1 : 0,
                });
            });
            return items;
        }

        // ── Add dynamic row ──
        $(document).on('click', '.growthai-agent-add-row', function () {
            var list = $(this).data('list');
            var placeholder = $(this).data('placeholder') || 'Campo';
            var container = $('#agent-' + list.replace(/_/g, '-') + '-list');
            var index = container.find('.growthai-dynamic-row').length;
            var html = '<div class="growthai-dynamic-row" data-builtin="0">' +
                '<label class="growthai-toggle" style="flex-shrink:0;">' +
                '<input type="hidden" value="0" />' +
                '<input type="checkbox" class="agent-dynamic-enabled" value="1" checked />' +
                '<span class="growthai-toggle-slider"></span>' +
                '</label>' +
                '<input type="text" class="agent-dynamic-label growthai-dynamic-label" value="" placeholder="' + placeholder + '" />' +
                '<input type="hidden" class="agent-dynamic-key" value="" />' +
                '<input type="hidden" class="agent-dynamic-builtin" value="0" />' +
                '<button type="button" class="button-link growthai-agent-remove-row" title="Remover" style="color:#dc3232;">' +
                '<span class="dashicons dashicons-trash"></span>' +
                '</button>' +
                '</div>';
            container.append(html);
            container.find('.growthai-dynamic-row:last .agent-dynamic-label').focus();
        });

        // ── Remove dynamic row ──
        $(document).on('click', '.growthai-agent-remove-row', function () {
            $(this).closest('.growthai-dynamic-row').remove();
        });

        // ── Toggle status ──
        $(document).on('click', '.growthai-agent-toggle-status', function () {
            var id = $(this).data('id');
            var status = $(this).data('status');

            $.post(growthaiAgents.ajaxUrl, {
                action: 'growthai_agent_toggle_status',
                nonce: growthaiAgents.nonce,
                id: id,
                status: status,
            }, function (response) {
                if (response.success) {
                    location.reload();
                }
            });
        });

        // ── Prompt char counter ──
        $('#agent-prompt').on('input', function () {
            $('#agent-prompt-counter').text($(this).val().length);
        });

        // ── Icon type toggle (per-agent appearance is Pro-only; this handler is harmless when the toggle isn't rendered) ──
        $('input[name="agent_icon_type"]').on('change', function () {
            var isCustom = $(this).val() === 'custom';
            $('#growthai-icons-gallery').toggle(!isCustom);
            $('#growthai-icon-upload').toggle(isCustom);
        });

        // ── Icon gallery ──
        if (typeof growthaiAgents !== 'undefined' && growthaiAgents.icons && growthaiAgents.icons.length > 0) {
            var gallery = $('#growthai-icons-gallery');
            if (gallery.length) {
                var selected = $('#agent-icon-preset').val() || 'chat-bubble';
                $.each(growthaiAgents.icons, function (_, icon) {
                    var isSelected = icon.name === selected ? ' growthai-icon-selected' : '';
                    gallery.append(
                        '<div class="growthai-icon-item' + isSelected + '" data-name="' + icon.name + '" title="' + icon.label + '">' +
                        icon.svg +
                        '</div>'
                    );
                });
                gallery.on('click', '.growthai-icon-item', function () {
                    gallery.find('.growthai-icon-item').removeClass('growthai-icon-selected');
                    $(this).addClass('growthai-icon-selected');
                    $('#agent-icon-preset').val($(this).data('name'));
                });
            }
        }

        // ── Custom icon upload (WP Media Library) ──
        $('#growthai-upload-icon-btn').on('click', function (e) {
            e.preventDefault();
            var frame = wp.media({
                title: 'Selecionar Icone',
                button: { text: 'Usar esta imagem' },
                multiple: false,
            });
            frame.on('select', function () {
                var attachment = frame.state().get('selection').first().toJSON();
                $('#agent-icon-custom').val(attachment.url);
                var preview = $('#growthai-icon-upload .growthai-icon-preview');
                if (preview.length) {
                    preview.attr('src', attachment.url);
                } else {
                    $('#growthai-icon-upload').append('<img src="' + attachment.url + '" class="growthai-icon-preview" />');
                }
            });
            frame.open();
        });

        // ── Color picker init ──
        if ($.fn.wpColorPicker) {
            $('.growthai-color-picker').wpColorPicker();
        }
    });
})(jQuery);
