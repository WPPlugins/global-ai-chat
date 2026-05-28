(function ($) {
    'use strict';

    var adminConfig = window.growthaiAdmin || {};

    $(document).ready(function () {
        initColorPickers();
        initIconGallery();
        initIconUpload();
        initIconTypeToggle();
        initDropzone();
        initDocumentDelete();
        initPromptCounter();
        initPreview();
        initCompliancePreview();
        initDynamicLists();
    });

    function initColorPickers() {
        $('.growthai-color-picker').wpColorPicker({
            change: function () {
                setTimeout(updatePreview, 50);
            },
        });
    }

    function initIconGallery() {
        var gallery = $('#growthai-icons-gallery');
        var selected = $('#growthai_icon_preset').val() || 'chat-bubble';

        if (!adminConfig.icons || !gallery.length) return;

        adminConfig.icons.forEach(function (icon) {
            var option = $('<div class="growthai-icon-option" />')
                .attr('data-icon', icon.name)
                .attr('title', icon.label)
                .html(icon.svg);

            if (icon.name === selected) {
                option.addClass('growthai-icon-selected');
            }

            option.on('click', function () {
                gallery.find('.growthai-icon-selected').removeClass('growthai-icon-selected');
                $(this).addClass('growthai-icon-selected');
                $('#growthai_icon_preset').val(icon.name);
                updatePreview();
            });

            gallery.append(option);
        });
    }

    function initIconUpload() {
        var frame;

        $('#growthai-upload-icon-btn').on('click', function (e) {
            e.preventDefault();

            if (frame) {
                frame.open();
                return;
            }

            frame = wp.media({
                title: 'Selecionar Icone',
                button: { text: 'Usar como icone' },
                multiple: false,
                library: { type: ['image/svg+xml', 'image/png', 'image/jpeg'] },
            });

            frame.on('select', function () {
                var attachment = frame.state().get('selection').first().toJSON();
                $('#growthai_icon_custom').val(attachment.url);

                var preview = $('#growthai-icon-upload .growthai-icon-preview');
                if (preview.length) {
                    preview.attr('src', attachment.url);
                } else {
                    $('#growthai-icon-upload').append(
                        '<img src="' + attachment.url + '" class="growthai-icon-preview" />'
                    );
                }

                updatePreview();
            });

            frame.open();
        });
    }

    function initIconTypeToggle() {
        $('input[name="growthai_icon_type"]').on('change', function () {
            var type = $(this).val();
            if (type === 'preset') {
                $('#growthai-icons-gallery').show();
                $('#growthai-icon-upload').hide();
            } else {
                $('#growthai-icons-gallery').hide();
                $('#growthai-icon-upload').show();
            }
            updatePreview();
        });
    }

    function initDropzone() {
        var dropzone = $('#growthai-dropzone');
        var fileInput = $('#growthai-file-input');

        if (!dropzone.length) return;

        dropzone.on('click', function () {
            fileInput.trigger('click');
        });

        dropzone.on('dragover dragenter', function (e) {
            e.preventDefault();
            e.stopPropagation();
            dropzone.addClass('growthai-dragover');
        });

        dropzone.on('dragleave drop', function (e) {
            e.preventDefault();
            e.stopPropagation();
            dropzone.removeClass('growthai-dragover');
        });

        dropzone.on('drop', function (e) {
            var files = e.originalEvent.dataTransfer.files;
            if (files.length) uploadFiles(files);
        });

        fileInput.on('change', function () {
            if (this.files.length) uploadFiles(this.files);
            this.value = '';
        });
    }

    function uploadFiles(files) {
        for (var i = 0; i < files.length; i++) {
            uploadFile(files[i]);
        }
    }

    function uploadFile(file) {
        var progress = $('#growthai-upload-progress');
        var progressFill = progress.find('.growthai-progress-fill');
        var progressText = progress.find('.growthai-progress-text');

        progress.show();
        progressFill.css('width', '0%');
        progressText.text('A enviar ' + file.name + '...');

        var formData = new FormData();
        formData.append('action', 'growthai_upload_document');
        formData.append('nonce', adminConfig.nonce);
        formData.append('document', file);
        var agentForm = $('#growthai-agent-form');
        if (agentForm.length) { formData.append('agent_id', agentForm.data('agent-id') || '0'); }

        $.ajax({
            url: adminConfig.ajaxUrl,
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            xhr: function () {
                var xhr = new XMLHttpRequest();
                xhr.upload.addEventListener('progress', function (e) {
                    if (e.lengthComputable) {
                        var pct = Math.round((e.loaded / e.total) * 100);
                        progressFill.css('width', pct + '%');
                    }
                });
                return xhr;
            },
            success: function (response) {
                if (response.success) {
                    progressText.text(file.name + ' enviado com sucesso!');
                    setTimeout(function () { location.reload(); }, 1000);
                } else {
                    progressText.text('Erro: ' + (response.data.message || 'Falha no upload.'));
                    progressFill.css({ width: '100%', background: '#dc3232' });
                }
            },
            error: function () {
                progressText.text('Erro de conexao. Tente novamente.');
                progressFill.css({ width: '100%', background: '#dc3232' });
            },
        });
    }

    function initDocumentDelete() {
        $(document).on('click', '.growthai-delete-doc', function () {
            if (!confirm('Tem a certeza que deseja remover este documento?')) return;

            var btn = $(this);
            var fileId = btn.data('file-id');
            var row = btn.closest('tr');

            btn.prop('disabled', true).text('A remover...');

            var agentForm = $('#growthai-agent-form');
            $.post(adminConfig.ajaxUrl, {
                action: 'growthai_delete_document',
                nonce: adminConfig.nonce,
                file_id: fileId,
                agent_id: agentForm.length ? (agentForm.data('agent-id') || '0') : '0',
            }, function (response) {
                if (response.success) {
                    row.fadeOut(300, function () { row.remove(); });
                } else {
                    alert('Erro: ' + (response.data.message || 'Falha ao remover.'));
                    btn.prop('disabled', false).text('Remover');
                }
            });
        });
    }

    function initPromptCounter() {
        var textarea = $('#growthai_custom_prompt');
        var counter = $('#growthai-prompt-counter');
        if (!textarea.length || !counter.length) return;

        function update() {
            counter.text(textarea.val().length);
        }

        textarea.on('input', update);
        update();
    }

    function initPreview() {
        var preview = $('#growthai-preview');
        if (!preview.length) return;
        updatePreview();
    }

    function updatePreview() {
        var preview = $('#growthai-preview');
        if (!preview.length) return;

        var buttonColor = $('#growthai_button_color').val() || '#4f46e5';
        var chatColor = $('#growthai_chat_color').val() || '#4f46e5';
        var title = $('#growthai_chat_title').val() || 'Assistente IA';

        var iconHTML = '';
        var iconType = $('input[name="growthai_icon_type"]:checked').val() || 'preset';
        if (iconType === 'preset') {
            var selected = $('#growthai-icons-gallery .growthai-icon-selected');
            if (selected.length) iconHTML = selected.html();
        } else {
            var customUrl = $('#growthai_icon_custom').val();
            if (customUrl) iconHTML = '<img src="' + customUrl + '" />';
        }

        preview.html(
            '<div class="growthai-preview-button" style="background:' + buttonColor + '">' +
            iconHTML +
            '</div>' +
            '<div class="growthai-preview-chat">' +
            '<div class="growthai-preview-chat-header" style="background:' + hexToRgba(chatColor, 0.3) + '">' +
            title +
            '</div>' +
            '<div class="growthai-preview-chat-body">' +
            '<div class="growthai-preview-chat-bubble" style="background:' + chatColor + '">Ola!</div>' +
            '</div>' +
            '</div>'
        );
    }

    function initCompliancePreview() {
        var textarea = $('#growthai_compliance_text');
        var pageSelect = $('#growthai_policy_page');
        var preview = $('#growthai-compliance-preview');

        if (!textarea.length || !preview.length) return;

        function update() {
            var text = textarea.val();
            var pageTitle = pageSelect.find('option:selected').text().trim();
            if (pageTitle === '-- Selecionar pagina --') pageTitle = 'politica de uso de IA';

            var rendered = text.replace(
                '{policy_link}',
                '<a href="#">' + pageTitle + '</a>'
            );
            preview.html(rendered);
        }

        textarea.on('input', update);
        pageSelect.on('change', update);
        update();
    }

    function initDynamicLists() {
        $(document).on('click', '.growthai-add-row', function () {
            var option = $(this).data('option');
            var placeholder = $(this).data('placeholder') || '';
            var list = $(this).prev('.growthai-dynamic-list');
            var index = list.children().length;
            var row = '<div class="growthai-dynamic-row" data-builtin="0">' +
                '<label class="growthai-toggle" style="flex-shrink:0;">' +
                    '<input type="hidden" name="' + option + '[' + index + '][enabled]" value="0" />' +
                    '<input type="checkbox" name="' + option + '[' + index + '][enabled]" value="1" checked />' +
                    '<span class="growthai-toggle-slider"></span>' +
                '</label>' +
                '<input type="text" name="' + option + '[' + index + '][label]" value="" placeholder="' + placeholder + '" class="growthai-dynamic-label" />' +
                '<input type="hidden" name="' + option + '[' + index + '][key]" value="" />' +
                '<input type="hidden" name="' + option + '[' + index + '][builtin]" value="0" />' +
                '<button type="button" class="button-link growthai-remove-row" style="color:#dc3232;"><span class="dashicons dashicons-trash"></span></button>' +
            '</div>';
            list.append(row);
            list.children().last().find('.growthai-dynamic-label').focus();
        });

        $(document).on('click', '.growthai-remove-row', function () {
            $(this).closest('.growthai-dynamic-row').remove();
        });
    }

    function hexToRgba(hex, alpha) {
        if (!hex || hex.charAt(0) !== '#') return 'rgba(79,70,229,' + alpha + ')';
        var r = parseInt(hex.slice(1, 3), 16);
        var g = parseInt(hex.slice(3, 5), 16);
        var b = parseInt(hex.slice(5, 7), 16);
        return 'rgba(' + r + ',' + g + ',' + b + ',' + alpha + ')';
    }
})(jQuery);
