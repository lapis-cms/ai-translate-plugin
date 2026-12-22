// The AI Translate panel (More → AI Translate): translates the current page into a draft
// in another configured locale using DeepL or an OpenAI-compatible LLM.
export default function (lapis) {
    const { api, h, t, toast } = lapis;

    const providerName = (provider) => {
        if (provider === 'deepl') return t('ai_translate.provider_deepl');
        if (provider === 'openai') return t('ai_translate.provider_openai');
        return provider || '';
    };

    lapis.registerPanel('ai-translate', {
        label: t('ai_translate.title'),
        render(body) {
            const cfg = lapis.plugin('ai-translate') ?? { configured: false, provider: null, locales: {} };
            const page = lapis.page;

            if (!cfg.configured) {
                body.append(
                    h('div', { class: 'lp-callout' }, t('ai_translate.not_configured')),
                    h('p', { class: 'lp-help' }, t('ai_translate.setup_hint')),
                    h('pre', { class: 'lp-pre' },
                        '# DeepL (Free keys ending in :fx auto-detect api-free.deepl.com)\n'
                        + 'DEEPL_API_KEY=your-key:fx\n\n'
                        + '# Or any OpenAI-compatible LLM\n'
                        + 'AI_API_KEY=sk-...\n'
                        + 'AI_MODEL=gpt-4o-mini\n'
                        + '# AI_API_URL=https://api.openai.com/v1/chat/completions',
                    ),
                );
                return;
            }

            const currentLocale = page?.locale || lapis.locale;
            const targets = Object.entries(cfg.locales ?? {}).filter(([code]) => code !== currentLocale);

            if (targets.length === 0) {
                body.append(h('p', { class: 'lp-empty' }, t('ai_translate.no_target_locales')));
                return;
            }

            if (!page?.id) {
                body.append(h('p', { class: 'lp-empty' }, t('ai_translate.save_page_first')));
                return;
            }

            const select = h('select', { class: 'lp-select', id: 'lp-ai-translate-locale' },
                ...targets.map(([code, name]) => h('option', { value: code }, `${name} (${code.toUpperCase()})`)),
            );

            const feedback = h('div', { class: 'lp-plugin-panel', 'aria-live': 'polite' });
            let busy = false;

            const button = h('button', {
                class: 'lp-btn lp-btn-primary',
                type: 'button',
                onclick: async () => {
                    if (busy) return;
                    busy = true;
                    button.disabled = true;
                    select.disabled = true;
                    button.setAttribute('aria-busy', 'true');
                    button.textContent = t('ai_translate.translating');
                    feedback.replaceChildren();

                    const targetCode = select.value;
                    const targetName = cfg.locales?.[targetCode] ?? targetCode.toUpperCase();

                    try {
                        const result = await api('ai-translate/page', {
                            page_id: page.id,
                            target_locale: targetCode,
                        });

                        const summary = t('ai_translate.success', {
                            count: result.blocks_translated ?? 0,
                            locale: targetName,
                        });

                        feedback.replaceChildren(
                            h('div', { class: 'lp-callout' },
                                h('p', {}, summary),
                                result.url
                                    ? h('p', {}, h('a', { class: 'lp-btn lp-btn-secondary lp-btn-sm', href: result.url }, t('ai_translate.open_draft')))
                                    : null,
                            ),
                        );
                        toast(summary);
                    } catch (error) {
                        const message = error?.message || String(error);
                        feedback.replaceChildren(h('p', { class: 'lp-field-error' }, message));
                        toast(message, 'error');
                    } finally {
                        busy = false;
                        button.disabled = false;
                        select.disabled = false;
                        button.removeAttribute('aria-busy');
                        button.textContent = t('ai_translate.translate_button');
                    }
                },
            }, t('ai_translate.translate_button'));

            body.append(
                h('p', { class: 'lp-help' }, t('ai_translate.provider_label', { provider: providerName(cfg.provider) })),
                h('div', { class: 'lp-field' },
                    h('label', { class: 'lp-label', for: 'lp-ai-translate-locale' }, t('ai_translate.target_locale')),
                    select,
                ),
                h('p', { class: 'lp-help' }, t('ai_translate.draft_notice')),
                h('div', { class: 'lp-actions' }, button),
                feedback,
            );
        },
    });
}
