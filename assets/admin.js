(function () {
    'use strict';

    var preview = document.querySelector('.elegant-toc-preview-frame .elegant-toc');
    var themeOptions = document.querySelectorAll('.elegant-toc-color-option input[type="radio"]');
    var navButtons = document.querySelectorAll('.et-nav-btn');
    var form = document.getElementById('elegant-toc-settings-form');
    var resetBtn = document.getElementById('et-reset-btn');
    var cancelBtn = document.getElementById('et-cancel-btn');

    // 1. 主题选择与实时预览联动
    themeOptions.forEach(function (radio) {
        radio.addEventListener('change', function () {
            var theme = this.value;
            if (preview) {
                if ('auto' === theme) {
                    preview.removeAttribute('data-et-theme');
                } else {
                    preview.setAttribute('data-et-theme', theme);
                }
            }
            themeOptions.forEach(function (r) {
                var option = r.closest('.elegant-toc-color-option');
                if (option) {
                    option.classList.toggle('is-checked', r.checked);
                    if (r.checked) {
                        option.style.borderColor = '#2563eb';
                    } else {
                        var originalBorder = option.getAttribute('data-border') || '#e5e7eb';
                        option.style.borderColor = originalBorder;
                    }
                }
            });
        });
    });

    // 2. 左侧分区导航点击平滑滚动
    navButtons.forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            var targetId = this.getAttribute('data-target');
            var targetEl = document.getElementById(targetId);
            if (targetEl) {
                targetEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
            navButtons.forEach(function (b) { b.classList.remove('is-active'); });
            this.classList.add('is-active');
        });
    });

    // 3. 滚动监测（Scrollspy）自动高亮左侧导航
    if ('IntersectionObserver' in window) {
        var cards = document.querySelectorAll('.et-card');
        var observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    var id = entry.target.id;
                    navButtons.forEach(function (b) {
                        b.classList.toggle('is-active', b.getAttribute('data-target') === id);
                    });
                }
            });
        }, { rootMargin: '-20% 0px -70% 0px' });

        cards.forEach(function (card) { observer.observe(card); });
    }

    // 4. 取消按钮：重置表单为加载时的初始值
    if (cancelBtn && form) {
        cancelBtn.addEventListener('click', function () {
            form.reset();
            // 重新触发当前选中的 theme radio 还原预览
            var checkedRadio = form.querySelector('.elegant-toc-color-option input[type="radio"]:checked');
            if (checkedRadio) {
                checkedRadio.dispatchEvent(new Event('change'));
            }
        });
    }

    // 5. 恢复默认设置按钮
    if (resetBtn && form) {
        resetBtn.addEventListener('click', function () {
            var confirmMsg = (window.elegantTocAdmin && window.elegantTocAdmin.confirmReset)
                ? window.elegantTocAdmin.confirmReset
                : '确定要将所有设置恢复为默认值吗？点击保存后生效。';
            if (!window.confirm(confirmMsg)) {
                return;
            }

            // 启用开关
            var enableSwitch = document.getElementById('et-enabled-switch');
            if (enableSwitch) enableSwitch.checked = true;

            // 显示位置（恢复勾选 post 和 page）
            var postTypeChecks = form.querySelectorAll('input[name="elegant_toc_options[post_types][]"]');
            postTypeChecks.forEach(function (cb) {
                cb.checked = (cb.value === 'post' || cb.value === 'page');
            });

            // 最少标题数
            var minHeadings = document.getElementById('et-min-headings');
            if (minHeadings) minHeadings.value = 3;

            // 顶部偏移量
            var offsetInput = document.getElementById('et-scroll-offset');
            if (offsetInput) offsetInput.value = '';

            // 标题层级（恢复勾选 H2, H3, H4）
            var headingChecks = form.querySelectorAll('input[name="elegant_toc_options[heading_levels][]"]');
            headingChecks.forEach(function (cb) {
                cb.checked = (cb.value === 'h2' || cb.value === 'h3' || cb.value === 'h4');
            });

            // 配色主题（浅灰默认）
            var lightRadio = form.querySelector('.elegant-toc-color-option input[value="light"]');
            if (lightRadio) {
                lightRadio.checked = true;
                lightRadio.dispatchEvent(new Event('change'));
            }
        });
    }
})();
