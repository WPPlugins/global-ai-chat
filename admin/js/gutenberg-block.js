(function () {
    'use strict';

    var el = wp.element.createElement;
    var registerBlockType = wp.blocks.registerBlockType;
    var InspectorControls = wp.blockEditor.InspectorControls;
    var PanelBody = wp.components.PanelBody;
    var SelectControl = wp.components.SelectControl;
    var TextControl = wp.components.TextControl;
    var ColorPicker = wp.components.ColorPicker;
    var config = window.growthaiBlock || {};

    var agentOptions = [{ label: 'Agente padrao', value: '' }];
    if (config.agents) {
        config.agents.forEach(function (a) {
            agentOptions.push({ label: a.label, value: a.slug });
        });
    }

    registerBlockType('growthai/chat', {
        title: 'Global AI Chat',
        icon: 'format-chat',
        category: 'widgets',
        keywords: ['chat', 'ai', 'growthai', 'agente', 'bot'],
        attributes: {
            agent:           { type: 'string', default: '' },
            width:           { type: 'string', default: '100%' },
            height:          { type: 'string', default: '600px' },
            chatColor:       { type: 'string', default: '' },
            userBubbleColor: { type: 'string', default: '' },
            bgColor:         { type: 'string', default: '' },
        },

        edit: function (props) {
            var attrs = props.attributes;

            if (config.hasShortcode !== '1') {
                return el('div', {
                    style: {
                        padding: '20px',
                        background: '#f1f5f9',
                        border: '1px solid #cbd5e1',
                        borderRadius: '8px',
                        textAlign: 'center',
                        color: '#334155',
                        fontSize: '13px',
                    },
                }, 'Inline shortcode rendering is currently disabled.');
            }

            var agentLabel = 'Agente padrao';
            agentOptions.forEach(function (o) {
                if (o.value === attrs.agent) agentLabel = o.label;
            });

            return el('div', {},
                // Inspector (sidebar controls)
                el(InspectorControls, {},
                    el(PanelBody, { title: 'Agente de IA', initialOpen: true },
                        el(SelectControl, {
                            label: 'Agente',
                            value: attrs.agent,
                            options: agentOptions,
                            onChange: function (v) { props.setAttributes({ agent: v }); },
                        }),
                        el(TextControl, {
                            label: 'Largura',
                            value: attrs.width,
                            onChange: function (v) { props.setAttributes({ width: v }); },
                            help: 'Ex: 100%, 70%, 600px',
                        }),
                        el(TextControl, {
                            label: 'Altura',
                            value: attrs.height,
                            onChange: function (v) { props.setAttributes({ height: v }); },
                            help: 'Ex: 600px, 80vh',
                        })
                    ),
                    el(PanelBody, { title: 'Cores', initialOpen: false },
                        el('p', { style: { fontSize: '12px', color: '#64748b' } }, 'Deixe vazio para usar as cores do agente.'),
                        el('label', { style: { fontSize: '12px', fontWeight: 600, display: 'block', marginBottom: '4px' } }, 'Cor principal'),
                        attrs.chatColor ? el(ColorPicker, {
                            color: attrs.chatColor,
                            onChangeComplete: function (c) { props.setAttributes({ chatColor: c.hex }); },
                            disableAlpha: true,
                        }) : el('button', {
                            className: 'button button-small',
                            onClick: function () { props.setAttributes({ chatColor: '#4f46e5' }); },
                            style: { marginBottom: '12px' },
                        }, 'Definir cor'),
                        attrs.chatColor ? el('button', {
                            className: 'button-link',
                            onClick: function () { props.setAttributes({ chatColor: '' }); },
                            style: { fontSize: '11px', color: '#dc3232', display: 'block', marginBottom: '16px' },
                        }, 'Remover cor') : null,

                        el('label', { style: { fontSize: '12px', fontWeight: 600, display: 'block', marginBottom: '4px' } }, 'Cor do balao do utilizador'),
                        attrs.userBubbleColor ? el(ColorPicker, {
                            color: attrs.userBubbleColor,
                            onChangeComplete: function (c) { props.setAttributes({ userBubbleColor: c.hex }); },
                            disableAlpha: true,
                        }) : el('button', {
                            className: 'button button-small',
                            onClick: function () { props.setAttributes({ userBubbleColor: '#4f46e5' }); },
                            style: { marginBottom: '12px' },
                        }, 'Definir cor'),
                        attrs.userBubbleColor ? el('button', {
                            className: 'button-link',
                            onClick: function () { props.setAttributes({ userBubbleColor: '' }); },
                            style: { fontSize: '11px', color: '#dc3232', display: 'block', marginBottom: '16px' },
                        }, 'Remover cor') : null,

                        el('label', { style: { fontSize: '12px', fontWeight: 600, display: 'block', marginBottom: '4px' } }, 'Cor de fundo'),
                        attrs.bgColor ? el(ColorPicker, {
                            color: attrs.bgColor,
                            onChangeComplete: function (c) { props.setAttributes({ bgColor: c.hex }); },
                            disableAlpha: true,
                        }) : el('button', {
                            className: 'button button-small',
                            onClick: function () { props.setAttributes({ bgColor: '#0f172a' }); },
                            style: { marginBottom: '12px' },
                        }, 'Definir cor'),
                        attrs.bgColor ? el('button', {
                            className: 'button-link',
                            onClick: function () { props.setAttributes({ bgColor: '' }); },
                            style: { fontSize: '11px', color: '#dc3232', display: 'block' },
                        }, 'Remover cor') : null
                    )
                ),

                // Preview placeholder
                el('div', {
                    style: {
                        background: 'linear-gradient(135deg, #0f172a 0%, #1e1b4b 100%)',
                        borderRadius: '12px',
                        padding: '40px 20px',
                        textAlign: 'center',
                        color: '#fff',
                        minHeight: '200px',
                        display: 'flex',
                        flexDirection: 'column',
                        alignItems: 'center',
                        justifyContent: 'center',
                    },
                },
                    el('div', {
                        style: {
                            width: '48px', height: '48px',
                            background: attrs.chatColor || '#4f46e5',
                            borderRadius: '12px',
                            display: 'flex', alignItems: 'center', justifyContent: 'center',
                            marginBottom: '16px',
                        },
                    }, el('span', { className: 'dashicons dashicons-format-chat', style: { color: '#fff', fontSize: '24px' } })),
                    el('div', { style: { fontSize: '16px', fontWeight: 600 } }, 'Global AI Chat'),
                    el('div', { style: { fontSize: '12px', color: 'rgba(255,255,255,0.6)', marginTop: '4px' } },
                        (attrs.agent ? agentLabel : 'Agente padrao') + ' \u00B7 ' + attrs.width + ' \u00D7 ' + attrs.height
                    )
                )
            );
        },

        save: function () {
            return null; // Dynamic block — rendered server-side
        },
    });
})();
