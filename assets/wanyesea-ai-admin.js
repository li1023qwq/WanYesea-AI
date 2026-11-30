(function ($) {
    'use strict';

    var ADMIN = window.wanyeseaAiAdmin || {};

    function syncCustomAuthorField($root) {
        var $mode = $root.find('select[name$="[comment_reply_author_mode]"]');
        var $field = $root.find('[data-wya-author-custom]');
        if (!$mode.length || !$field.length) {
            return;
        }
        $field.toggleClass('is-hidden', $mode.val() !== 'custom');
    }

    function activateTabFromQuery($root) {
        var tab = $root.data('wya-active-tab');
        if (!tab) {
            try {
                tab = new URLSearchParams(window.location.search).get('tab');
            } catch (e) {
                tab = null;
            }
        }
        if (!tab) {
            return;
        }
        var $btn = $root.find('.wy-adm__tab[data-wy-adm-tab="' + tab + '"]');
        if ($btn.length) {
            $btn.trigger('click');
        }
    }

    function notice($el, msg, isError) {
        if (!$el || !$el.length) {
            return;
        }
        $el.removeClass('is-ok is-err').addClass(isError ? 'is-err' : 'is-ok').text(msg || '');
    }

    function bindBackup($root) {
        var $notice = $root.find('[data-wya-backup-notice]');
        var $importNotice = $root.find('[data-wya-import-notice]');
        var $autoNotice = $root.find('[data-wya-autobackup-notice]');

        $root.on('click', '[data-wya-backup-runnow]', function () {
            var $btn = $(this);
            $btn.prop('disabled', true);
            $.get(ADMIN.ajaxUrl, { action: 'wanyesea_ai_backup_run_now', nonce: ADMIN.backupNonce })
                .done(function (res) {
                    notice($autoNotice, (res && res.data && res.data.msg) || '已执行', !(res && res.success));
                    if (res && res.success) {
                        window.setTimeout(function () { window.location.reload(); }, 800);
                    } else {
                        $btn.prop('disabled', false);
                    }
                })
                .fail(function () {
                    notice($autoNotice, '请求失败', true);
                    $btn.prop('disabled', false);
                });
        });

        $root.on('click', '[data-wya-backup-create]', function () {
            if (!window.confirm('备份会保存上游 API Key 明文。请确保备份文件不会泄露给他人，确认继续？')) {
                return;
            }
            $.get(ADMIN.ajaxUrl, { action: 'wanyesea_ai_backup_create', nonce: ADMIN.backupNonce })
                .done(function (res) {
                    notice($notice, (res && res.data && res.data.msg) || '备份成功', !(res && res.success));
                    if (res && res.success) {
                        window.setTimeout(function () { window.location.reload(); }, 600);
                    }
                })
                .fail(function () { notice($notice, '请求失败', true); });
        });

        $root.on('click', '[data-wya-backup-restore]', function () {
            var key = $(this).data('wya-backup-restore');
            if (!window.confirm('确认恢复到此备份？')) {
                return;
            }
            $.get(ADMIN.ajaxUrl, { action: 'wanyesea_ai_backup_restore', key: key, nonce: ADMIN.backupNonce })
                .done(function (res) {
                    notice($notice, (res && res.data && res.data.msg) || '已恢复', !(res && res.success));
                    if (res && res.success) {
                        window.setTimeout(function () { window.location.reload(); }, 800);
                    }
                })
                .fail(function () { notice($notice, '请求失败', true); });
        });

        $root.on('click', '[data-wya-backup-delete]', function () {
            var key = $(this).data('wya-backup-delete');
            if (!window.confirm('确认删除此备份？')) {
                return;
            }
            $.get(ADMIN.ajaxUrl, { action: 'wanyesea_ai_backup_delete', key: key, nonce: ADMIN.backupNonce })
                .done(function (res) {
                    notice($notice, (res && res.data && res.data.msg) || '已删除', !(res && res.success));
                    if (res && res.success) {
                        window.setTimeout(function () { window.location.reload(); }, 500);
                    }
                })
                .fail(function () { notice($notice, '请求失败', true); });
        });

        $root.on('click', '[data-wya-backup-surplus]', function () {
            if (!window.confirm('按保留策略清理多余备份？手动与自动分别按设定份数保留。')) {
                return;
            }
            $.get(ADMIN.ajaxUrl, { action: 'wanyesea_ai_backup_delete_surplus', nonce: ADMIN.backupNonce })
                .done(function (res) {
                    notice($notice, (res && res.data && res.data.msg) || (res && res.data && res.data.msg), !(res && res.success));
                    if (res && res.success) {
                        window.setTimeout(function () { window.location.reload(); }, 500);
                    }
                })
                .fail(function () { notice($notice, '请求失败', true); });
        });

        $root.on('click', '[data-wya-export-run]', function () {
            if (!window.confirm('导出文件包含上游 API Key 明文与供应商配置，请妥善保管。确认导出？')) {
                return;
            }
            $.post(ADMIN.ajaxUrl, { action: 'wanyesea_ai_options_export', nonce: ADMIN.exportNonce })
                .done(function (res) {
                    if (!res || !res.success || !res.data || !res.data.json) {
                        notice($importNotice, '导出失败', true);
                        return;
                    }
                    var blob = new Blob([res.data.json], { type: 'application/json;charset=utf-8' });
                    var url = URL.createObjectURL(blob);
                    var a = document.createElement('a');
                    a.href = url;
                    a.download = res.data.filename || 'WanYesea_AI.json';
                    document.body.appendChild(a);
                    a.click();
                    a.remove();
                    URL.revokeObjectURL(url);
                    notice($importNotice, '已导出', false);
                })
                .fail(function () { notice($importNotice, '导出失败', true); });
        });

        $root.on('click', '[data-wya-import-run]', function () {
            var json = ($root.find('[data-wya-import-json]').val() || '').toString().trim();
            if (!json) {
                notice($importNotice, '请先粘贴 JSON', true);
                return;
            }
            if (!window.confirm('导入将覆盖当前配置（会自动备份），确认继续？')) {
                return;
            }
            $.post(ADMIN.ajaxUrl, {
                action: 'wanyesea_ai_options_import',
                import_data: json,
                _wanyesea_import_nonce: ADMIN.importNonce,
            })
                .done(function (res) {
                    notice($importNotice, (res && res.data && res.data.msg) || '导入完成', !(res && res.success));
                    if (res && res.success) {
                        window.setTimeout(function () { window.location.reload(); }, 800);
                    }
                })
                .fail(function () { notice($importNotice, '导入失败', true); });
        });
    }

    function bindRouting($root) {
        var $panel = $root.find('[data-wy-adm-panel="routing"]');
        if (!$panel.length) {
            return;
        }

        function syncModelList($row) {
            var capability = String($row.find('[data-wya-routing-capability]').val() || 'text');
            if (capability !== 'image') {
                capability = 'text';
            }
            $row.find('[data-wya-routing-model]').attr('list', 'wya-routing-' + capability + '-models');
        }

        function reindex() {
            $panel.find('[data-wya-routing-row]').each(function (index) {
                $(this).find('select, input').each(function () {
                    var name = $(this).attr('name');
                    if (!name) {
                        return;
                    }
                    $(this).attr('name', name.replace(/routing\[overrides\]\[\d+\]/, 'routing[overrides][' + index + ']'));
                });
            });
        }

        $panel.on('click', '[data-wya-routing-add]', function () {
            var $rows = $panel.find('[data-wya-routing-rows]');
            var $first = $rows.find('[data-wya-routing-row]').first();
            if (!$first.length) {
                return;
            }

            var $clone = $first.clone();
            $clone.find('input[type="text"], input[type="number"]').val('');
            $clone.find('select').prop('selectedIndex', 0);
            $clone.find('input[type="checkbox"]').prop('checked', true);
            $rows.append($clone);
            reindex();
            syncModelList($clone);
        });

        $panel.on('change', '[data-wya-routing-capability]', function () {
            syncModelList($(this).closest('[data-wya-routing-row]'));
        });

        $panel.on('click', '[data-wya-routing-remove]', function () {
            var $rows = $panel.find('[data-wya-routing-rows]');
            if ($rows.find('[data-wya-routing-row]').length <= 1) {
                $rows.find('input[type="text"]').val('');
                $rows.find('select').prop('selectedIndex', 0);
                $rows.find('[data-wya-routing-row]').each(function () {
                    syncModelList($(this));
                });
                return;
            }
            $(this).closest('[data-wya-routing-row]').remove();
            reindex();
        });

        $panel.find('[data-wya-routing-row]').each(function () {
            syncModelList($(this));
        });
    }

    function boot() {
        var $root = $('.wy-adm--ai').first();
        if (!$root.length) {
            return;
        }
        syncCustomAuthorField($root);
        bindBackup($root);
        bindRouting($root);
        activateTabFromQuery($root);

        $root.on('change', 'select[name$="[comment_reply_author_mode]"]', function () {
            syncCustomAuthorField($root);
        });
    }

    $(document).ready(boot);
})(jQuery);
