(function ($) {
    'use strict';

    var CFG = window.wanyeseaAiProviders || {};
    var state = {
        rows: [],
        filter: '',
        view: 'all',
        detail: null,
        modalMode: '', // detail | create
        busy: false
    };

    var $modal = null;
    var modalOpener = null;
    var noticeTimer = null;

    function esc(value) {
        return String(value === undefined || value === null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function api(path, method, body) {
        return $.ajax({
            url: (CFG.restUrl || '').replace(/\/$/, '') + path,
            method: method || 'GET',
            data: body ? JSON.stringify(body) : undefined,
            contentType: 'application/json',
            dataType: 'json',
            beforeSend: function (xhr) {
                if (CFG.restNonce) {
                    xhr.setRequestHeader('X-WP-Nonce', CFG.restNonce);
                }
            }
        });
    }

    function apiError(xhr, fallback) {
        if (xhr && xhr.responseJSON && xhr.responseJSON.message) {
            return xhr.responseJSON.message;
        }
        return fallback || (CFG.i18n && CFG.i18n.networkError) || '请求失败';
    }

    function $list() {
        return $('[data-wya-provider-list]');
    }

    function $root() {
        return $('[data-wya-providers]').first();
    }

    function modalTheme() {
        var $themeRoot = $root().closest('.wy-adm--ai');
        return {
            root: $themeRoot,
            dark: $themeRoot.hasClass('wy-adm--dark') || $('body').hasClass('wy-ui-dark')
        };
    }

    function syncModalTheme() {
        if (!$modal || !$modal.length) {
            return;
        }

        var theme = modalTheme();
        $modal.toggleClass('wy-adm--dark', theme.dark);

        // 弹窗挂到 body 后不再继承页面根节点上的动态强调色变量。
        if (theme.root.length) {
            var style = theme.root.attr('style') || '';
            if (style) {
                $modal.attr('style', style);
            } else {
                $modal.removeAttr('style');
            }
        }
    }

    function notice(msg, isError) {
        var $box = $root().find('[data-wya-provider-notice]');
        if (!$box.length) {
            $box = $('<div class="wya-prov__notice" data-wya-provider-notice aria-live="polite"></div>').prependTo($root());
        }
        $box.removeClass('is-ok is-err').addClass(isError ? 'is-err' : 'is-ok').text(msg || '');
        if ($modal && !$modal.prop('hidden')) {
            $modal.find('[data-wya-modal-notice]')
                .removeClass('is-ok is-err')
                .addClass(isError ? 'is-err' : 'is-ok')
                .text(msg || '');
        }
        window.clearTimeout(noticeTimer);
        noticeTimer = window.setTimeout(function () {
            $box.text('');
            if ($modal) {
                $modal.find('[data-wya-modal-notice]').text('');
            }
        }, 4000);
    }

    function timeAgo(ts) {
        ts = parseInt(ts, 10) || 0;
        if (!ts) {
            return '未获取';
        }
        var diff = Math.max(0, Math.floor(Date.now() / 1000) - ts);
        if (diff < 60) {
            return '刚刚';
        }
        if (diff < 3600) {
            return Math.floor(diff / 60) + ' 分钟前';
        }
        if (diff < 86400) {
            return Math.floor(diff / 3600) + ' 小时前';
        }
        return Math.floor(diff / 86400) + ' 天前';
    }

    function statusBadge(row) {
        if (!row.enabled) {
            return '<span class="wya-badge wya-badge--warn">已停用</span>';
        }
        if (!row.available) {
            return '<span class="wya-badge wya-badge--warn">未就绪</span>';
        }
        if (row.models_ready === false) {
            return '<span class="wya-badge wya-badge--warn">无可用模型</span>';
        }
        if (row.routable === false) {
            return '<span class="wya-badge wya-badge--warn">无路由模型</span>';
        }
        return '<span class="wya-badge wya-badge--ok">可用</span>';
    }

    function rowHtml(row) {
        var icon = row.icon
            ? '<img src="' + esc(row.icon) + '" alt="">'
            : '<i class="' + esc(row.fa_icon || 'fa fa-cloud') + '"></i>';

        var keyText = row.key_count
            ? (row.key_mask + (row.usable_keys !== row.key_count ? '（' + row.usable_keys + '/' + row.key_count + ' 可用）' : ''))
            : '未配置密钥';

        var meta = [];
        if (row.host) {
            meta.push(esc(row.host));
        }
        if (row.models_total) {
            meta.push('· ' + row.models_enabled + '/' + row.models_total + ' 个模型');
        } else {
            meta.push('· 未获取模型');
        }

        return ''
            + '<div class="wya-prov__row' + (row.enabled ? '' : ' is-off') + '" data-wya-provider-row="' + esc(row.id) + '"'
            + ' data-search="' + esc((row.label + ' ' + row.id + ' ' + row.host).toLowerCase()) + '">'
            + '  <span class="wya-prov__icon">' + icon + '</span>'
            + '  <span class="wya-prov__main">'
            + '    <span class="wya-prov__name">' + esc(row.label) + statusBadge(row) + '</span>'
            + '    <span class="wya-prov__meta">' + meta.join(' ') + '</span>'
            + '  </span>'
            + '  <span class="wya-prov__key" title="使用中的密钥">' + esc(keyText) + '</span>'
            + '  <label class="wy-adm__switch wya-prov__switch" title="参与路由与测试">'
            + '    <input type="checkbox" data-wya-provider-toggle="' + esc(row.id) + '"' + (row.enabled ? ' checked' : '') + '>'
            + '    <span class="wy-adm__track" aria-hidden="true"></span>'
            + '  </label>'
            + '  <button type="button" class="button button-small wya-prov__open" data-wya-provider-open="' + esc(row.id) + '">配置</button>'
            + '</div>';
    }

    function catalogItemHtml(row) {
        var icon = row.icon
            ? '<img src="' + esc(row.icon) + '" alt="">'
            : '<i class="' + esc(row.fa_icon || 'fa fa-cloud') + '"></i>';

        return ''
            + '<button type="button" class="wya-prov__catalog-item" data-wya-provider-open="' + esc(row.id) + '">'
            + '  <span class="wya-prov__icon">' + icon + '</span>'
            + '  <span class="wya-prov__catalog-text">'
            + '    <span class="wya-prov__catalog-name">' + esc(row.label) + '</span>'
            + '    <span class="wya-prov__catalog-meta">' + esc(row.host || '未配置') + '</span>'
            + '  </span>'
            + '</button>';
    }

    function manualTileHtml() {
        return ''
            + '<button type="button" class="wya-prov__catalog-item wya-prov__catalog-item--manual" data-wya-provider-add>'
            + '  <span class="wya-prov__icon"><i class="fa fa-plus"></i></span>'
            + '  <span class="wya-prov__catalog-text">'
            + '    <span class="wya-prov__catalog-name">手动添加</span>'
            + '    <span class="wya-prov__catalog-meta">自建 OpenAI 兼容 / Anthropic 站点</span>'
            + '  </span>'
            + '</button>';
    }

    function renderList() {
        var rows = state.rows.filter(function (row) {
            if (!state.filter) {
                return true;
            }
            var hay = (row.label + ' ' + row.id + ' ' + (row.host || '')).toLowerCase();
            return hay.indexOf(state.filter) !== -1;
        });

        var configured = rows.filter(function (row) {
            return !!row.configured;
        });
        var catalog = rows.filter(function (row) {
            return !row.configured;
        });

        var html = '';

        if (configured.length) {
            html += '<div class="wya-prov__group">' + configured.map(rowHtml).join('') + '</div>';
        } else {
            html += '<div class="wya-prov__empty muted-3-color em09">还没有已配置的供应商，从下方「添加供应商」开始。</div>';
        }

        html += '<div class="wya-prov__catalog">'
            + '  <div class="wya-prov__catalog-head">添加供应商</div>'
            + '  <div class="wya-prov__catalog-grid">'
            + (catalog.map(catalogItemHtml).join('') + manualTileHtml())
            + '  </div>'
            + '</div>';

        $list().html(html);
    }

    function loadList() {
        return api('/providers', 'GET').done(function (res) {
            state.rows = (res && res.providers) || [];
            renderList();
        }).fail(function (xhr) {
            $list().html('<p class="muted-3-color em09">' + esc(apiError(xhr, '供应商加载失败')) + '</p>');
        });
    }

    /* ------------------------------------------------------------ 弹窗骨架 */

    function ensureModal() {
        if ($modal && $modal.length) {
            return $modal;
        }

        var theme = modalTheme();

        $modal = $(''
            + '<div class="wya-modal wy-adm wy-adm--ai'
            + (theme.dark ? ' wy-adm--dark' : '')
            + '" data-wya-provider-modal hidden>'
            + '  <div class="wya-modal__mask" data-wya-modal-close></div>'
            + '  <div class="wya-modal__panel" role="dialog" aria-modal="true" aria-labelledby="wya-modal-heading" tabindex="-1">'
            + '    <div class="wya-modal__body" data-wya-modal-body></div>'
            + '  </div>'
            + '</div>');

        $('body').append($modal);
        syncModalTheme();

        $modal.on('click', '[data-wya-modal-close]', function () {
            closeModal();
        });

        $modal.on('keydown', function (event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                closeModal();
            } else if (event.key === 'Tab') {
                var $focusable = $modal.find('button:not(:disabled), input:not(:disabled), select:not(:disabled), a[href]')
                    .filter(':visible');
                if (!$focusable.length) {
                    event.preventDefault();
                    $modal.find('.wya-modal__panel').trigger('focus');
                    return;
                }
                var onPanel = document.activeElement === $modal.find('.wya-modal__panel')[0];
                if (event.shiftKey && (onPanel || document.activeElement === $focusable[0])) {
                    event.preventDefault();
                    $focusable.last().trigger('focus');
                } else if (!event.shiftKey && (onPanel || document.activeElement === $focusable[$focusable.length - 1])) {
                    event.preventDefault();
                    $focusable.first().trigger('focus');
                }
            }
        });

        return $modal;
    }

    function openModal(mode) {
        var $dialog = ensureModal();
        if ($dialog.prop('hidden')) {
            modalOpener = document.activeElement;
            $dialog.find('[data-wya-modal-notice]').text('');
        }
        syncModalTheme();
        $dialog.toggleClass('wya-modal--create', mode === 'create').prop('hidden', false);
        $('body').addClass('wya-modal-open');
    }

    function closeModal() {
        if ($modal) {
            $modal.prop('hidden', true);
        }
        $('body').removeClass('wya-modal-open');
        state.detail = null;
        state.modalMode = '';
        if (modalOpener && document.contains(modalOpener)) {
            modalOpener.focus();
        }
        modalOpener = null;
    }

    function modalBody(html) {
        var $dialog = ensureModal();
        var $scroll = $dialog.find('.wya-modal__scroll');
        var $notice = $dialog.find('[data-wya-modal-notice]');
        var message = $notice.text();
        var isError = $notice.hasClass('is-err');
        var scrollTop = $scroll.length ? $scroll.scrollTop() : 0;
        var active = document.activeElement;
        var focusSelector = active && active.hasAttribute('data-wya-model-view')
            ? '[data-wya-model-view="' + active.getAttribute('data-wya-model-view') + '"]'
            : '';
        $dialog.find('[data-wya-modal-body]').html(html);
        $dialog.find('.wya-modal__scroll').scrollTop(scrollTop);
        $dialog.find('[data-wya-modal-notice]').toggleClass('is-err', isError).text(message);
        if (focusSelector) {
            $dialog.find(focusSelector).trigger('focus');
        } else {
            $dialog.find('.wya-modal__panel').trigger('focus');
        }
    }

    function busy(on) {
        state.busy = !!on;
        ensureModal().find('button').prop('disabled', !!on);
    }

    /* ------------------------------------------------------------ 详情弹窗 */

    function capsLabel(caps) {
        var map = {
            text: '文本',
            vision: '视觉',
            image: '图像',
            embedding: '向量',
            rerank: '重排',
            audio: '音频',
            unknown: '未知'
        };
        return (caps || []).map(function (cap) {
            return map[cap] || cap;
        }).join('/') || '未知';
    }

    function accountRowHtml(account) {
        var statusMap = {
            active: '<span class="wya-badge wya-badge--ok">使用中</span>',
            cooling: '<span class="wya-badge wya-badge--warn">冷却中</span>',
            disabled: '<span class="wya-badge wya-badge--err">已失效</span>'
        };
        var status = statusMap[account.status] || esc(account.status);
        var note = account.last_error ? '<span class="wya-account__err">' + esc(account.last_error) + '</span>' : '';
        var used = account.last_used_at ? ('最近使用 ' + timeAgo(account.last_used_at)) : '尚未使用';

        return ''
            + '<div class="wya-account" data-account-id="' + esc(account.id) + '">'
            + '  <span class="wya-account__body">'
            + '    <span class="wya-account__key">' + esc(account.mask) + status + '</span>'
            + '    <span class="wya-account__meta">' + esc(account.label || '未命名') + ' · ' + esc(used) + note + '</span>'
            + '  </span>'
            + '  <span class="wya-account__actions">'
            + (account.status === 'active'
                ? '<button type="button" class="button button-small" data-wya-account-status="disabled">停用</button>'
                : '<button type="button" class="button button-small" data-wya-account-status="active">启用</button>')
            + '  <button type="button" class="button button-small wya-modal__danger" data-wya-account-remove>删除</button>'
            + '  </span>'
            + '</div>';
    }

    function modelChipHtml(model) {
        var cls = 'wya-chip' + (model.enabled ? ' is-on' : '');
        var usage = model.tokens > 0 ? '<span class="wya-chip__usage">' + esc(model.tokens) + ' tokens</span>' : '';
        return '<button type="button" class="' + cls + '" data-wya-model="' + esc(model.id) + '" aria-pressed="' + (model.enabled ? 'true' : 'false') + '">'
            + '<span class="wya-chip__id">' + esc(model.id) + '</span>'
            + '<span class="wya-chip__meta"><span class="wya-chip__caps">' + esc(capsLabel(model.capabilities)) + '</span>' + usage + '</span>'
            + '</button>';
    }

    var CAPABILITY_OPTIONS = [
        ['text', '文本'],
        ['vision', '视觉'],
        ['image', '图像'],
        ['embedding', '向量'],
        ['rerank', '重排'],
        ['audio', '音频'],
        ['unknown', '未知']
    ];

    function capabilityCheckboxes(name, selected) {
        selected = selected || [];
        return CAPABILITY_OPTIONS.map(function (item) {
            var checked = selected.indexOf(item[0]) !== -1 ? ' checked' : '';
            return '<label class="wya-cap">'
                + '<input type="checkbox" value="' + esc(item[0]) + '" data-wya-capability="' + esc(name) + '"' + checked + '>'
                + esc(item[1])
                + '</label>';
        }).join('');
    }

    function selectedCapabilities(name) {
        var caps = [];
        $modal.find('[data-wya-capability="' + name + '"]:checked').each(function () {
            caps.push($(this).val());
        });
        return caps;
    }

    function modelSelectHtml(detail, capability) {
        var models = (detail.models || []).filter(function (model) {
            return model.enabled && (model.capabilities || []).indexOf(capability) !== -1;
        });
        var options = models.map(function (model) {
            return '<option value="' + esc(model.id) + '">' + esc(model.id) + '</option>';
        }).join('');

        return '<select class="wy-adm__select" data-wya-test-model="' + esc(capability) + '">'
            + (options || '<option value="">（没有启用的模型）</option>')
            + '</select>';
    }

    function detailHtml(detail) {
        var endpoint = detail.endpoint || {};
        var cached = detail.models_cached_at ? ('缓存于 ' + timeAgo(detail.models_cached_at)) : '尚未获取';
        var accountsHtml = (detail.accounts || []).map(accountRowHtml).join('') || '<p class="wya-modal__empty">还没有密钥。添加一个 API Key 后即可调用。</p>';

        var models = (detail.models || []).filter(function (model) {
            if (state.view === 'selected' && !model.enabled) {
                return false;
            }
            if (state.view === 'usage' && !(model.tokens > 0)) {
                return false;
            }
            return true;
        });

        var modelsHtml = models.length
            ? models.map(modelChipHtml).join('')
            : '<p class="wya-modal__empty">没有模型。点「获取模型」或在下方手工添加。</p>';

        var protocolLabel = detail.protocol === 'anthropic' ? 'Anthropic Messages' : (detail.protocol === 'google' ? 'Google Gemini' : 'OpenAI 兼容');
        var endpointValue = detail.type === 'gateway' ? (endpoint.effective || '') : (endpoint.override || '');
        var officialHint = endpoint.official ? ('官方：' + endpoint.official) : '自建供应商';
        var endpointHint = detail.type === 'gateway'
            ? '根地址必填，只填到主机（可带端口），不要带 <code>/v1/chat/completions</code>。'
            : esc(officialHint) + '；留空表示直连官方，填写后该供应商走此地址。';
        var resetButton = detail.can_reset_endpoint
            ? '<button type="button" class="button" data-wya-endpoint-reset>恢复官方</button>'
            : '';
        var duplicateButton = detail.can_duplicate
            ? '<button type="button" class="button" data-wya-prov-duplicate>复制</button>'
            : '';

        return ''
            + '<header class="wya-modal__head">'
            + '  <span class="wya-prov__icon">' + (detail.icon ? '<img src="' + esc(detail.icon) + '" alt="">' : '<i class="' + esc(detail.fa_icon || 'fa fa-cloud') + '"></i>') + '</span>'
            + '  <span class="wya-modal__title">'
            + '    <strong id="wya-modal-heading">' + esc(detail.label) + '</strong>'
            + '    <span class="muted-3-color em09">' + esc(protocolLabel) + (detail.host ? ' · ' + esc(detail.host) : '') + '</span>'
            + '  </span>'
            + '  <label class="wya-modal__enable"><span>启用供应商</span>'
            + '    <span class="wy-adm__switch">'
            + '      <input type="checkbox" data-wya-prov-toggle' + (detail.enabled ? ' checked' : '') + '>'
            + '      <span class="wy-adm__track" aria-hidden="true"></span>'
            + '    </span>'
            + '  </label>'
            + '  <button type="button" class="wya-modal__x" data-wya-modal-close aria-label="关闭">&times;</button>'
            + '</header>'
            + '<div class="wya-modal__scroll">'
            + '  <section class="wya-modal__section wya-modal__section--identity">'
            + '    <div class="wya-modal__grid">'
            + '      <label class="wya-modal__field">名称<input type="text" class="wy-adm__input" data-wya-prov-name value="' + esc(detail.label) + '"></label>'
            + '      <label class="wya-modal__field">供应商 ID<input type="text" class="wy-adm__input" value="' + esc(detail.id) + '" readonly></label>'
            + '    </div>'
            + '  </section>'
            + '  <section class="wya-modal__section">'
            + '    <div class="wya-modal__section-head"><h4>账号与密钥</h4><span class="wya-modal__count">' + (detail.accounts || []).length + ' 个密钥</span></div>'
            + '    <p class="wya-modal__hint">请求优先使用可用密钥；遇 401/403/429 或额度不足时自动切换。</p>'
            + '    <div class="wya-accounts">' + accountsHtml + '</div>'
            + '    <div class="wya-modal__row wya-modal__row--key">'
            + '      <input type="text" class="wy-adm__input" data-wya-account-key aria-label="新的 API Key" autocomplete="off" placeholder="粘贴新的 API Key">'
            + '      <button type="button" class="button button-primary" data-wya-account-add>添加密钥</button>'
            + '    </div>'
            + '    <div class="wya-modal__minor"><button type="button" class="button" data-wya-account-reset>重置全部状态</button></div>'
            + '  </section>'
            + '  <section class="wya-modal__section">'
            + '    <div class="wya-modal__section-head"><h4>模型</h4><span class="wya-modal__count">' + esc(cached) + '</span></div>'
            + '    <div class="wya-model__toolbar">'
            + '      <div class="wya-model__views" role="group" aria-label="模型筛选">'
            + '        <button type="button" class="wya-model__view' + (state.view === 'all' ? ' is-active' : '') + '" data-wya-model-view="all" aria-pressed="' + (state.view === 'all') + '">全部</button>'
            + '        <button type="button" class="wya-model__view' + (state.view === 'selected' ? ' is-active' : '') + '" data-wya-model-view="selected" aria-pressed="' + (state.view === 'selected') + '">已启用</button>'
            + '        <button type="button" class="wya-model__view' + (state.view === 'usage' ? ' is-active' : '') + '" data-wya-model-view="usage" aria-pressed="' + (state.view === 'usage') + '">有用量</button>'
            + '      </div>'
            + '      <div class="wya-model__actions">'
            + '        <button type="button" class="button button-small" data-wya-model-all>全选</button>'
            + '        <button type="button" class="button button-small" data-wya-model-none>全不选</button>'
            + '        <button type="button" class="button button-small button-primary" data-wya-model-fetch>获取模型</button>'
            + '      </div>'
            + '    </div>'
            + '    <div class="wya-chips">' + modelsHtml + '</div>'
            + '    <div class="wya-model__editor">'
            + '      <div class="wya-model__editor-head"><h5>手工添加模型</h5><span>无法自动获取时使用</span></div>'
            + '      <div class="wya-modal__row">'
            + '        <input type="text" class="wy-adm__input" data-wya-model-add aria-label="手工添加模型 ID" placeholder="输入模型 ID">'
            + '        <button type="button" class="button" data-wya-model-add-run>添加模型</button>'
            + '      </div>'
            + '      <div class="wya-cap-group" data-wya-capability-group="add" aria-label="新模型能力">' + capabilityCheckboxes('add', ['text']) + '</div>'
            + '    </div>'
            + '    <div class="wya-model__editor">'
            + '      <div class="wya-model__editor-head"><h5>编辑模型能力</h5><span>选择已有模型后修改</span></div>'
            + '      <div class="wya-modal__row">'
            + '        <select class="wy-adm__select" data-wya-model-edit aria-label="选择要编辑的模型">'
            + ((detail.models || []).length
                ? (detail.models || []).map(function (model) {
                    return '<option value="' + esc(model.id) + '">' + esc(model.id) + '（' + esc(capsLabel(model.capabilities)) + '）</option>';
                }).join('')
                : '<option value="">（暂无可编辑模型）</option>')
            + '        </select>'
            + '        <button type="button" class="button" data-wya-model-caps-save>保存能力</button>'
            + '      </div>'
            + '      <div class="wya-cap-group" data-wya-capability-group="edit" aria-label="已有模型能力">' + capabilityCheckboxes('edit', []) + '</div>'
            + '    </div>'
            + '    <div class="wya-modal__minor"><button type="button" class="button" data-wya-model-clear>清除缓存</button></div>'
            + '  </section>'
            + '  <section class="wya-modal__section">'
            + '    <div class="wya-modal__section-head"><h4>API 端点</h4></div>'
            + '    <p class="wya-modal__hint">' + endpointHint + '</p>'
            + '    <div class="wya-modal__row">'
            + '      <input type="url" class="wy-adm__input" data-wya-endpoint aria-label="API 端点地址" value="' + esc(endpointValue) + '" placeholder="' + esc(endpoint.official || 'https://your-gateway.com') + '">'
            + '      <button type="button" class="button button-primary" data-wya-endpoint-save>保存端点</button>'
            + resetButton
            + '    </div>'
            + '    <div class="wya-modal__minor">'
            + '      <button type="button" class="button" data-wya-probe>测试连通</button>'
            + '      <span class="wya-modal__status" data-wya-probe-status aria-live="polite"></span>'
            + '    </div>'
            + '  </section>'
            + '  <section class="wya-modal__section">'
            + '    <div class="wya-modal__section-head"><h4>模型测试</h4></div>'
            + '    <div class="wya-test__item">'
            + '      <label class="wya-test__label">文本生成</label>'
            + '      <div class="wya-modal__row">'
            + modelSelectHtml(detail, 'text')
            + '        <input type="text" class="wy-adm__input" data-wya-test-prompt aria-label="文本测试提示词" value="' + esc((CFG.defaults || {}).textPrompt || '') + '">'
            + '        <button type="button" class="button button-primary" data-wya-test-run="text">测试模型</button>'
            + '      </div>'
            + '    </div>'
            + '    <div class="wya-test__item">'
            + '      <label class="wya-test__label">图像生成</label>'
            + '      <div class="wya-modal__row">'
            + modelSelectHtml(detail, 'image')
            + '        <input type="text" class="wy-adm__input" data-wya-test-prompt-image aria-label="出图测试提示词" value="' + esc((CFG.defaults || {}).imagePrompt || '') + '">'
            + '        <button type="button" class="button" data-wya-test-run="image">测试出图</button>'
            + '      </div>'
            + '    </div>'
            + '    <div class="wya-test-result" data-wya-test-result aria-live="polite"></div>'
            + '  </section>'
            + '</div>'
            + '<footer class="wya-modal__foot">'
            + (detail.can_remove ? '<button type="button" class="button wya-modal__danger" data-wya-prov-remove>移除供应商</button>' : '')
            + duplicateButton
            + '  <span class="wya-modal__notice" data-wya-modal-notice role="status"></span>'
            + '  <span class="wya-modal__grow"></span>'
            + '  <button type="button" class="button" data-wya-modal-close>关闭</button>'
            + '</footer>';
    }

    function openDetail(id) {
        openModal('detail');
        modalBody('<p class="wya-modal__loading" role="status">' + esc((CFG.i18n || {}).loading || '加载中…') + '</p>');

        api('/providers/' + encodeURIComponent(id), 'GET').done(function (detail) {
            state.detail = detail;
            state.modalMode = 'detail';
            state.view = 'all';
            modalBody(detailHtml(detail));
            syncModelCapabilityEditor();
        }).fail(function (xhr) {
            modalBody('<p class="wya-modal__loading is-error" role="alert">' + esc(apiError(xhr, '加载失败')) + '</p>');
        });
    }

    function createModalHtml() {
        return ''
            + '<header class="wya-modal__head">'
            + '  <span class="wya-modal__title"><strong id="wya-modal-heading">添加供应商</strong>'
            + '  <span class="muted-3-color em09">连接自己的 OpenAI 兼容或 Anthropic 站点</span></span>'
            + '  <button type="button" class="wya-modal__x" data-wya-modal-close aria-label="关闭">&times;</button>'
            + '</header>'
            + '<div class="wya-modal__scroll">'
            + '  <section class="wya-modal__section">'
            + '    <div class="wya-modal__grid">'
            + '      <label class="wya-modal__field">名称<input type="text" class="wy-adm__input" data-wya-create-name placeholder="例如：One API"></label>'
            + '      <label class="wya-modal__field">协议'
            + '        <select class="wy-adm__select" data-wya-create-mode>'
            + '          <option value="openai">OpenAI 兼容</option>'
            + '          <option value="anthropic">Anthropic Messages</option>'
            + '        </select>'
            + '      </label>'
            + '    </div>'
            + '    <label class="wya-modal__field">根地址<input type="url" class="wy-adm__input" data-wya-create-url placeholder="https://your-gateway.com"></label>'
            + '    <p class="wya-modal__hint">填到主机或端口即可，无需附加 <code>/v1/chat/completions</code>。</p>'
            + '    <label class="wya-modal__field"><span>API Key <span class="wya-modal__optional">选填</span></span><input type="text" class="wy-adm__input" data-wya-create-key autocomplete="off" placeholder="也可以创建后在账号与密钥中添加"></label>'
            + '  </section>'
            + '</div>'
            + '<footer class="wya-modal__foot">'
            + '  <span class="wya-modal__notice" data-wya-modal-notice role="status"></span>'
            + '  <span class="wya-modal__grow"></span>'
            + '  <button type="button" class="button" data-wya-modal-close>取消</button>'
            + '  <button type="button" class="button button-primary" data-wya-create-run>创建供应商</button>'
            + '</footer>';
    }

    function openCreate() {
        openModal('create');
        state.modalMode = 'create';
        state.detail = null;
        modalBody(createModalHtml());
    }

    /* ------------------------------------------------------------ 动作 */

    function refreshDetail(detail) {
        if (detail && detail.id) {
            state.detail = detail;
            modalBody(detailHtml(detail));
            syncModelCapabilityEditor();
        }
        loadList();
    }

    function syncModelCapabilityEditor() {
        var $select = ensureModal().find('[data-wya-model-edit]');
        if (!$select.length || !state.detail) {
            return;
        }
        $select.trigger('change');
    }

    function withBusy($btn, promise, okMsg) {
        busy(true);
        return promise.done(function (res) {
            if (okMsg) {
                notice(okMsg, false);
            }
            if (res && res.providers) {
                state.rows = res.providers;
                renderList();
            }
            if (res && res.id) {
                refreshDetail(res);
            } else if (res && res.detail && res.detail.id) {
                refreshDetail(res.detail);
            } else {
                loadList();
            }
        }).fail(function (xhr) {
            notice(apiError(xhr, '操作失败'), true);
        }).always(function () {
            busy(false);
            if ($btn) {
                $btn.prop('disabled', false);
            }
        });
    }

    function collectEnabledIds() {
        if (!state.detail) {
            return [];
        }
        return (state.detail.models || []).filter(function (model) {
            return model.enabled;
        }).map(function (model) {
            return model.id;
        });
    }

    function postAccounts(action, extra) {
        if (!state.detail) {
            return;
        }
        var body = $.extend({ action: action }, extra || {});
        withBusy(null, api('/providers/' + encodeURIComponent(state.detail.id) + '/accounts', 'POST', body));
    }

    function postModels(action, extra) {
        if (!state.detail) {
            return;
        }
        var body = $.extend({ action: action }, extra || {});
        var id = state.detail.id;

        return withBusy(null, api('/providers/' + encodeURIComponent(id) + '/models', 'POST', body))
            .fail(function () {
                // 乐观更新失败时从服务端重载，避免界面继续显示未保存的勾选状态。
                if (state.detail && state.detail.id === id) {
                    openDetail(id);
                }
            });
    }

    function runTest(capability) {
        if (!state.detail) {
            return;
        }
        var $panel = $modal.find('[data-wya-modal-body]');
        var $result = $panel.find('[data-wya-test-result]');
        var model = $panel.find('[data-wya-test-model="' + capability + '"]').val() || '';
        var prompt = capability === 'image'
            ? $panel.find('[data-wya-test-prompt-image]').val() || ''
            : $panel.find('[data-wya-test-prompt]').val() || '';

        if (!model) {
            $result.removeClass('is-ok').addClass('is-err').text('请先启用并选择一个模型');
            return;
        }

        $result.removeClass('is-ok is-err').text('执行中…');
        busy(true);

        $.post(CFG.ajaxUrl, {
            action: capability === 'image' ? 'wanyesea_ai_test_lab_image' : 'wanyesea_ai_test_lab_text',
            nonce: CFG.testNonce,
            provider_id: state.detail.id,
            model_id: model,
            prompt: prompt
        }).done(function (res) {
            if (res && res.success) {
                if (capability === 'image' && res.data.data_url) {
                    $result.removeClass('is-err').addClass('is-ok').html(
                        '<img src="' + esc(res.data.data_url) + '" alt="测试出图">'
                        + '<span>耗时 ' + esc(res.data.latency_ms) + 'ms</span>'
                    );
                } else {
                    $result.removeClass('is-err').addClass('is-ok').text(
                        (res.data.text || '成功') + '（' + (res.data.latency_ms || 0) + 'ms）'
                    );
                }
            } else {
                $result.removeClass('is-ok').addClass('is-err').text((res && res.data && res.data.message) || '测试失败');
            }
        }).fail(function (xhr) {
            var msg = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message
                ? xhr.responseJSON.data.message
                : '测试失败';
            $result.removeClass('is-ok').addClass('is-err').text(msg);
        }).always(function () {
            busy(false);
        });
    }

    /* ------------------------------------------------------------ 事件绑定 */

    function bind() {
        var $app = $root();
        if (!$app.length) {
            return;
        }

        $app.on('input', '[data-wya-provider-search]', function () {
            state.filter = ($(this).val() || '').toString().trim().toLowerCase();
            renderList();
        });

        $app.on('click', '[data-wya-provider-add]', function () {
            openCreate();
        });

        $app.on('click', '[data-wya-provider-open]', function () {
            openDetail($(this).attr('data-wya-provider-open'));
        });

        $app.on('click', '[data-wya-provider-row]', function (e) {
            if ($(e.target).closest('.wy-adm__switch, button').length) {
                return;
            }
            openDetail($(this).attr('data-wya-provider-row'));
        });

        $app.on('change', '[data-wya-provider-toggle]', function () {
            var $cb = $(this);
            var id = $cb.attr('data-wya-provider-toggle');
            var enabled = $cb.prop('checked');

            $cb.prop('disabled', true);
            api('/providers/' + encodeURIComponent(id) + '/settings', 'POST', { enabled: enabled })
                .done(function () {
                    notice(enabled ? '已启用' : '已停用', false);
                    loadList();
                })
                .fail(function (xhr) {
                    notice(apiError(xhr, '操作失败'), true);
                    $cb.prop('checked', !enabled);
                })
                .always(function () {
                    $cb.prop('disabled', false);
                });
        });

        var $m = ensureModal();

        $m.on('click', '[data-wya-prov-remove]', function () {
            if (!state.detail || !window.confirm('移除后该供应商的密钥与模型缓存都会删除，确定？')) {
                return;
            }
            var id = state.detail.id;
            withBusy(null, api('/providers/' + encodeURIComponent(id), 'DELETE'), '已移除').done(function () {
                closeModal();
            });
        });

        $m.on('click', '[data-wya-prov-duplicate]', function () {
            if (!state.detail) {
                return;
            }
            withBusy(null, api('/providers/' + encodeURIComponent(state.detail.id) + '/duplicate', 'POST', {}), '已复制');
        });

        $m.on('change', '[data-wya-prov-toggle]', function () {
            if (!state.detail) {
                return;
            }
            var enabled = $(this).prop('checked');
            state.detail.enabled = enabled;
            withBusy(null, api('/providers/' + encodeURIComponent(state.detail.id) + '/settings', 'POST', { enabled: enabled }));
        });

        $m.on('change', '[data-wya-prov-name]', function () {
            if (!state.detail) {
                return;
            }
            var name = $(this).val() || '';
            state.detail.label = name;
            withBusy(null, api('/providers/' + encodeURIComponent(state.detail.id) + '/settings', 'POST', { name: name }), '名称已保存');
        });

        $m.on('click', '[data-wya-account-add]', function () {
            var $input = $m.find('[data-wya-account-key]');
            var key = ($input.val() || '').toString().trim();
            if (!key) {
                notice('请先粘贴 API Key', true);
                return;
            }
            $input.val('');
            postAccounts('add', { key: key });
        });

        $m.on('click', '[data-wya-account-remove]', function () {
            var id = $(this).closest('[data-account-id]').attr('data-account-id');
            if (!window.confirm('删除该密钥？')) {
                return;
            }
            postAccounts('remove', { account_id: id });
        });

        $m.on('click', '[data-wya-account-status]', function () {
            var id = $(this).closest('[data-account-id]').attr('data-account-id');
            postAccounts('update', { account_id: id, status: $(this).attr('data-wya-account-status') });
        });

        $m.on('click', '[data-wya-account-reset]', function () {
            postAccounts('reset', {});
        });

        $m.on('click', '[data-wya-model]', function () {
            if (!state.detail) {
                return;
            }
            var id = $(this).attr('data-wya-model');
            (state.detail.models || []).forEach(function (model) {
                if (model.id === id) {
                    model.enabled = !model.enabled;
                }
            });
            postModels('enabled', { ids: collectEnabledIds() });
        });

        $m.on('click', '[data-wya-model-all]', function () {
            if (!state.detail) {
                return;
            }
            (state.detail.models || []).forEach(function (model) {
                model.enabled = true;
            });
            postModels('enabled', { ids: collectEnabledIds() });
        });

        $m.on('click', '[data-wya-model-none]', function () {
            if (!state.detail) {
                return;
            }
            (state.detail.models || []).forEach(function (model) {
                model.enabled = false;
            });
            postModels('enabled', { ids: [] });
        });

        $m.on('click', '[data-wya-model-view]', function () {
            state.view = $(this).attr('data-wya-model-view') || 'all';
            if (state.detail) {
                modalBody(detailHtml(state.detail));
                syncModelCapabilityEditor();
            }
        });

        $m.on('click', '[data-wya-model-fetch]', function () {
            if (!state.detail) {
                return;
            }
            var id = state.detail.id;
            notice('正在获取模型…', false);
            withBusy(null, api('/providers/' + encodeURIComponent(id) + '/fetch-models', 'POST', {}), null)
                .done(function (res) {
                    if (res && res.message) {
                        notice(res.message, !(res.detail));
                    }
                });
        });

        $m.on('click', '[data-wya-model-clear]', function () {
            if (!window.confirm('清除模型缓存？已勾选记录也会一起清空。')) {
                return;
            }
            postModels('clear', {});
        });

        $m.on('click', '[data-wya-model-add-run]', function () {
            var $input = $m.find('[data-wya-model-add]');
            var modelId = ($input.val() || '').toString().trim();
            if (!modelId) {
                return;
            }
            var capabilities = selectedCapabilities('add');
            if (!capabilities.length) {
                notice('请至少选择一种模型能力', true);
                return;
            }
            $input.val('');
            postModels('add', { model_id: modelId, capabilities: capabilities });
        });

        $m.on('change', '[data-wya-model-edit]', function () {
            if (!state.detail) {
                return;
            }
            var id = $(this).val();
            var editable = !!id;
            var model = null;
            (state.detail.models || []).forEach(function (item) {
                if (item.id === id) {
                    model = item;
                }
            });
            $m.find('[data-wya-capability="edit"]').each(function () {
                $(this).prop('checked', !!model && (model.capabilities || []).indexOf($(this).val()) !== -1);
                $(this).prop('disabled', !editable);
            });
            $m.find('[data-wya-model-caps-save]').prop('disabled', !editable);
        });

        $m.on('click', '[data-wya-model-caps-save]', function () {
            var modelId = ($m.find('[data-wya-model-edit]').val() || '').toString();
            if (!modelId) {
                return;
            }
            var capabilities = selectedCapabilities('edit');
            if (!capabilities.length) {
                notice('请至少选择一种模型能力', true);
                return;
            }
            postModels('capabilities', { model_id: modelId, capabilities: capabilities });
        });

        $m.on('click', '[data-wya-endpoint-save]', function () {
            if (!state.detail) {
                return;
            }
            var url = ($m.find('[data-wya-endpoint]').val() || '').toString().trim();
            withBusy(null, api('/providers/' + encodeURIComponent(state.detail.id) + '/endpoint', 'POST', { url: url }), '端点已保存');
        });

        $m.on('click', '[data-wya-endpoint-reset]', function () {
            if (!state.detail || !window.confirm('恢复为官方端点？')) {
                return;
            }
            withBusy(null, api('/providers/' + encodeURIComponent(state.detail.id) + '/endpoint', 'POST', { url: '' }), '已恢复官方端点');
        });

        $m.on('click', '[data-wya-probe]', function () {
            if (!state.detail) {
                return;
            }
            var $status = $m.find('[data-wya-probe-status]');
            $status.text('检测中…');
            api('/providers/' + encodeURIComponent(state.detail.id) + '/probe', 'POST', {}).done(function (res) {
                $status.text((res.message || '') + (res.latency_ms ? '（' + res.latency_ms + 'ms）' : ''));
            }).fail(function (xhr) {
                $status.text(apiError(xhr, '检测失败'));
            });
        });

        $m.on('click', '[data-wya-test-run]', function () {
            runTest($(this).attr('data-wya-test-run') || 'text');
        });

        $m.on('click', '[data-wya-create-run]', function () {
            var body = {
                name: ($m.find('[data-wya-create-name]').val() || '').toString().trim(),
                base_url: ($m.find('[data-wya-create-url]').val() || '').toString().trim(),
                mode: $m.find('[data-wya-create-mode]').val() || 'openai',
                key: ($m.find('[data-wya-create-key]').val() || '').toString().trim()
            };
            if (!body.base_url) {
                notice('请填写根地址', true);
                return;
            }
            withBusy(null, api('/providers', 'POST', body), '已创建').done(function (res) {
                if (res && res.id) {
                    openDetail(res.id);
                }
            });
        });
    }

    function init() {
        if (!$root().length || !CFG.restUrl) {
            return;
        }
        bind();
        loadList();
    }

    $(document).ready(init);
})(jQuery);
