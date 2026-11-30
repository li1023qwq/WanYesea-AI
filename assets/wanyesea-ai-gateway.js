/**
 * 网关 Tab（对外接入点）交互。
 *
 * 这个 Tab 不再是「添加出站中转站」的表单，而是把本站已经跑起来的
 * OpenAI / Anthropic 兼容接入点展示出来：地址、密钥、示例、调用记录。
 * 所有交互走 admin-ajax（wanyesea_ai_gateway_admin），与后端
 * 30-ai-gateway-admin.php 的动作一一对应。
 */
(function ($) {
    'use strict';

    var CFG = window.wanyeseaAiGateway || {};

    function $panel() {
        return $('.wy-adm--ai [data-wy-adm-panel="gateway"]');
    }

    function esc(s) {
        return $('<div/>').text(s == null ? '' : String(s)).html();
    }

    function ajaxUrl(action, data) {
        var $box = $('[data-wya-gateway-keys]').first();
        var url = $box.length && $box.attr('data-ajax') ? $box.attr('data-ajax') : '';
        var nonce = $box.length && $box.attr('data-nonce') ? $box.attr('data-nonce') : '';
        return $.ajax({
            url: url,
            method: 'POST',
            dataType: 'json',
            data: $.extend({ action: action, nonce: nonce }, data || {}),
        });
    }

    function fail(xhr, fallback) {
        var msg = fallback || '请求失败';
        if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.msg) {
            msg = xhr.responseJSON.data.msg;
        }
        return msg;
    }

    /* ---------- 复制 ---------- */

    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        }
        // 回退：剪贴板不可用时（http 站点）用临时 textarea。
        return new Promise(function (resolve, reject) {
            var $ta = $('<textarea></textarea>').attr({
                readonly: 'readonly',
                'aria-hidden': 'true'
            }).css({ position: 'fixed', top: '-1000px', opacity: '0' }).val(text);
            $('body').append($ta);
            $ta[0].select();
            var ok = false;
            try {
                ok = document.execCommand('copy');
            } catch (e) {
                ok = false;
            }
            $ta.remove();
            ok ? resolve() : reject(new Error('copy failed'));
        });
    }

    function flashCopied($btn) {
        var $label = $btn.find('.wya-code__copy-label');
        var original = $label.length ? $label.text() : $btn.text();
        if ($label.length) {
            $label.text('已复制');
        } else {
            $btn.text('已复制');
        }
        window.setTimeout(function () {
            if ($label.length) {
                $label.text(original);
            } else {
                $btn.text(original);
            }
        }, 1400);
    }

    $(document).on('click', '[data-wya-copy]', function () {
        var $btn = $(this);
        var $pre = $('#' + $btn.attr('data-wya-copy'));
        if (!$pre.length) {
            return;
        }
        var text = $pre.text();
        copyText(text).then(function () {
            flashCopied($btn);
        }).catch(function () {
            window.prompt('自动复制失败，请手动选中复制：', text);
        });
    });

    // 地址行上的复制按钮（一键带走 Base URL）
    $(document).on('click', '[data-wya-copy-text]', function () {
        var text = $(this).attr('data-wya-copy-text') || '';
        copyText(text).then(function () {
            var $btn = $(this);
            var original = $btn.text();
            $btn.text('已复制');
            window.setTimeout(function () { $btn.text(original); }, 1400);
        }.bind(this)).catch(function () {
            window.prompt('自动复制失败，请手动选中复制：', text);
        });
    });

    /* ---------- 示例代码 tab ---------- */

    $(document).on('click', '[data-wya-sample-tab]', function () {
        var id = $(this).attr('data-wya-sample-tab');
        var $wrap = $(this).closest('[data-wya-samples]');
        $wrap.find('[data-wya-sample-tab]').removeClass('is-active');
        $(this).addClass('is-active');
        $wrap.find('[data-wya-sample-pane]').removeClass('is-active');
        $wrap.find('[data-wya-sample-pane="' + id + '"]').addClass('is-active');
    });

    /* ---------- 端点总开关 ---------- */

    $(document).on('change', '[data-wya-gateway-endpoint-toggle]', function () {
        var $cb = $(this);
        var enabled = $cb.prop('checked');
        var $hint = $('[data-wya-gateway-endpoint-hint]').first();

        $cb.prop('disabled', true);
        $hint.text('保存中…');
        ajaxUrl('wanyesea_ai_gateway_endpoint_toggle', { enabled: enabled ? '1' : '0' })
            .done(function (res) {
                $hint.text(res && res.data && res.data.msg ? res.data.msg : '已保存');
                $('[data-wya-gateway-endpoint]').attr('data-on', enabled ? '1' : '0');
                refreshTables();
            })
            .fail(function (xhr) {
                $hint.text(fail(xhr, '保存失败'));
                $cb.prop('checked', !enabled);
            })
            .always(function () {
                $cb.prop('disabled', false);
                window.setTimeout(function () { $hint.text(''); }, 2600);
            });
    });

    /* ---------- 访问密钥 CRUD ---------- */

    function keysBox() {
        return $('[data-wya-gateway-keys]').first();
    }

    function refreshTables() {
        var $box = keysBox();
        if (!$box.length) {
            return;
        }
        ajaxUrl('wanyesea_ai_gateway_panel_refresh')
            .done(function (res) {
                if (!res || !res.data) {
                    return;
                }
                if (res.data.keys_html) {
                    $box.html(res.data.keys_html);
                }
                var $logs = $('[data-wya-gateway-logs]').first();
                if ($logs.length && res.data.logs_html) {
                    $logs.html(res.data.logs_html);
                }
                // 状态点 / Base URL / 端点矩阵：直接换成后端最新渲染的接入块。
                var $access = $('[data-wya-gateway-access]').first();
                if ($access.length && res.data.access_html) {
                    $access.html(res.data.access_html);
                }
            });
    }

    $(document).on('click', '[data-wya-gateway-key-create]', function () {
        var $btn = $(this);
        var $box = keysBox();
        var name = ($box.find('[data-wya-gateway-key-name]').val() || '').toString().trim();

        $btn.prop('disabled', true);
        ajaxUrl('wanyesea_ai_gateway_key_create', { name: name, scopes: '*' })
            .done(function (res) {
                var token = res && res.data ? res.data.token : '';
                var $out = $box.find('[data-wya-gateway-key-token]');
                if (token) {
                    $out.val(token).show();
                    $box.find('[data-wya-gateway-key-token-wrap]').show();
                    copyText(token).catch(function () { /* 用户手动复制 */ });
                }
                refreshTables();
            })
            .fail(function (xhr) {
                window.alert(fail(xhr, '创建失败'));
            })
            .always(function () {
                $btn.prop('disabled', false);
            });
    });

    $(document).on('click', '[data-wya-gateway-key-status]', function () {
        var id = $(this).attr('data-wya-gateway-key-status');
        var status = $(this).attr('data-wya-gateway-key-status-value');
        ajaxUrl('wanyesea_ai_gateway_key_status', { id: id, status: status })
            .done(refreshTables)
            .fail(function (xhr) { window.alert(fail(xhr, '操作失败')); });
    });

    $(document).on('click', '[data-wya-gateway-key-delete]', function () {
        var id = $(this).attr('data-wya-gateway-key-delete');
        if (!window.confirm('删除后使用该密钥的客户端会立即失效，确定删除？')) {
            return;
        }
        ajaxUrl('wanyesea_ai_gateway_key_delete', { id: id })
            .done(refreshTables)
            .fail(function (xhr) { window.alert(fail(xhr, '删除失败')); });
    });

    $(document).on('click', '[data-wya-gateway-logs-purge]', function () {
        if (!window.confirm('确定清空全部调用记录？')) {
            return;
        }
        ajaxUrl('wanyesea_ai_gateway_logs_purge')
            .done(refreshTables)
            .fail(function (xhr) { window.alert(fail(xhr, '清空失败')); });
    });

    $(document).on('click', '[data-wya-gateway-key-token-copy]', function () {
        var $input = $('[data-wya-gateway-key-token]');
        if (!$input.length) {
            return;
        }
        copyText($input.val())
            .then(function () {
                var $btn = $(this);
                var original = $btn.text();
                $btn.text('已复制');
                window.setTimeout(function () { $btn.text(original); }, 1400);
            }.bind(this))
            .catch(function () {
                $input[0].select();
            });
    });

    /* ---------- 切 Tab 时刷新调用记录 ---------- */

    $(document).on('click', '.wy-adm--ai .wy-adm__tab[data-wy-adm-tab="gateway"]', function () {
        window.setTimeout(function () {
            if ($panel().hasClass('is-active')) {
                refreshTables();
            }
        }, 80);
    });
}(jQuery));