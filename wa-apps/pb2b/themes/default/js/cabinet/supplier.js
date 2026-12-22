(function ($) {
    $.Cabinet.registerPage('accreditation', {
        tabs: null,
        customerRequestTable: null,
        idCustomerRequestTable: null,

        init: function(root) {
            this.root = root;
            this.idCustomerRequestTable = '#customerRequestTable';
            this.tabs = new TabManager({
                container: '.cabinet-container',
            });


            this.bindEvents();
            this.initTables();
        },

        bindEvents: function (){
            $('.create-request').click(function () {
                var dialog = new $.DialogManager({
                    url: `/cabinet/accreditation/form/request/`,
                    width: '500px',
                    onOpen: function($container) {
                        var $form = $container.find('form');

                        $form.on('input', '#comment', function() {
                            const max = this.maxLength || 200;
                            const length = this.value.length;

                            $(this).siblings('.char-counter').text(length + '/' + max);
                        });

                        $form.fSend({
                            onSuccess: function() {
                                htmx.trigger('.js-main-content', 'refresh');
                                dialog.close();
                            }
                        });


                        $form.find('#select_documents').select2({
                            language: 'ru',
                            placeholder: 'Выбрать',
                            allowClear: true,
                            multiple: true,
                            ajax: {
                                url: '/api/categories',
                                dataType: 'json',
                                delay: 250,
                                data: function (params) {
                                    return { search: params.term };
                                },
                                processResults: function (data) {
                                    return {
                                        results: data.map(item => ({
                                            id: item.id,
                                            text: item.name
                                        }))
                                    };
                                },
                                cache: true
                            }
                        });
                    }
                });
            });
        },

        initTables: function (){
            const self = this;

            this.customerRequestTable = $(this.idCustomerRequestTable).DataTable({
                order: [[0, 'desc']],
                deferLoading: 0,
                ajax: {
                    url: '/api/supplier/docflow/request/list/',
                    type: 'GET',
                    dataSrc: 'payload'
                },
                columnDefs: [
                    ...$.Cabinet.getBaseColumnDefs(),
                    {
                        targets: 0,
                        render: function (data, type, row, meta) {
                            if (!data) return '';
                            return `<a class="button link large" hx-get="request/${row.id}/">${data}</a>`;
                        }
                    },
                    {
                        targets: 1,
                        render: function (data, type, row, meta) {
                            if (!data) return '';
                            return data.fullname;
                        }
                    },
                    {
                        target: 2,
                        type: 'datetime',
                        render: function(data, type, row) {
                            if (!data) return '';

                            const dt = luxon.DateTime.fromFormat(data, 'yyyy-MM-dd HH:mm:ss').setLocale('ru');
                            const months = [
                                'Янв', 'Фев', 'Мар', 'Апр', 'Май', 'Июн',
                                'Июл', 'Авг', 'Сен', 'Окт', 'Ноя', 'Дек'
                            ];
                            return `${dt.toFormat('dd')} ${months[dt.month - 1]} ${dt.toFormat('yyyy, HH:mm')}`;
                        },
                    },
                    {
                        target: 4,
                        render: function (data, type, row, meta) {
                            if (!data) return '';
                            return `<span class="badge ${data.type}">${data.name}</span>`;
                        }
                    },
                    {
                        target: 5,
                        type: 'datetime',
                        render: function(data, type, row) {
                            if (!data) return '';
                            return luxon.DateTime.fromFormat(data, 'yyyy-MM-dd HH:mm:ss').toFormat('dd.MM.yyyy');
                        },
                    }
                ],
                columns: [
                    { data: 'procedure_code' },
                    { data: 'company_reviewer' },
                    { data: 'expires_datetime' },
                    { data: 'code' },
                    { data: 'status' },
                    { data: 'create_datetime' },
                ],
            });
        }
    })

    $.Cabinet.registerPage('request', {
        $root: null,
        id: null,
        cards: null,
        $submitRequest: null,
        $cancelRequest: null,
        MAX_SIZE: null,

        init(root) {
            this.$root = $(root);
            this.id = this.$root.data("id");
            this.cards = new Map();
            this.$submitRequest = this.$root.find(".submit-request");
            this.$cancelRequest = this.$root.find(".cancel-request");
            this.MAX_SIZE = 10 * 1024 * 1024;

            this.initCards();
            this.bindEvents();
        },

        MODE_MAP: {
            empty:          "editable",
            uploaded:       "editable",
            loading:        "locked",
            success:        "readonly",
            error:          "editable",
            error_format:   "editable",
            error_size:     "editable",
            rejected:       "editable",
            server_edit:    "editable",
            server_locked:  "readonly"
        },

        PERMISSIONS: {
            locked:   { view: false, edit: false, comment: false },
            readonly: { view: true,  edit: false, comment: false },
            editable: { view: true,  edit: true,  comment: true  }
        },

        createFileState(opts = {}) {
            return {
                data: opts.data || null,
                name: opts.name || "",
                size: opts.size || "",
                text: opts.text || ""
            };
        },

        getMode(status) {
            return this.MODE_MAP[status] || "editable";
        },

        getPermissions(status) {
            const mode = this.getMode(status);
            return this.PERMISSIONS[mode];
        },



        initCards() {
            this.$root.find("[data-doc]").each((_, el) => {
                const $card = $(el);
                const id = $card.data("id");

                const state = this.buildState($card);
                this.cards.set(id, state);

                this.renderCard(id);
            });
        },

        buildState($card) {
            const raw = JSON.parse($card.attr("data-state") || "{}");
            let file = this.createFileState();
            let status = null;

            if (raw.file) {
                file = this.createFileState({
                    name: raw.file.name,
                    size: $.FileUtils.formatFileSize(raw.file.size),
                    text: "Документ загружен"
                });
                status = raw.rejected ? "rejected" : "server_edit";
            }
            else {
                file = this.createFileState();
                status = "empty";
            }

            if (!raw.status)
                status = "server_locked";

            return {
                file,
                status: status,
                comment: raw.comment || "",
                editing: false
            };
        },

        setState(id, patch) {
            const prev = this.cards.get(id);
            const next = { ...prev, ...patch };

            this.cards.set(id, next);
            this.renderCard(id);
            this.onChange?.();
        },


        bindEvents() {
            this.$submitRequest.click(() => this.handleSubmit());
            this.$cancelRequest.click(() => this.handleCancel());

            this.$root.on("click", "[data-action]", async (e) => {
                const action = $(e.currentTarget).data("action");
                const id = $(e.currentTarget).closest("[data-doc]").data("id");

                switch (action) {
                    case "attach":
                    case "replace-file":
                        await this.handleAttach(id);
                        break;

                    case "add-comment":
                    case "edit-comment":
                        this.setState(id, { editing: true });
                        break;

                    case "cancel-comment":
                        this.setState(id, { editing: false });
                        break;

                    case "save-comment":
                        this.handleSaveComment(id);
                        break;

                    case "preview-file": {
                        const file = this.cards.get(id)?.file;
                        if (file?.url) window.open(file.url, '_blank', 'noopener');
                        break;
                    }

                    case "remove-file":
                        this.setState(id, {
                            file: this.createFileState(),
                            comment: "",
                            status: "empty",
                            editing: false
                        });
                        break;
                }
            });
        },

        async handleAttach(id) {
            const file = await this.getFileFromDialog();
            if (!file) return;

            if (!$.FileUtils.isDocFile(file)) {
                this.setState(id, {
                    file: this.createFileState(),
                    status: "error_format",
                    comment: "",
                    editing: false
                });
                return;
            }

            if (file.size > this.MAX_SIZE) {
                this.setState(id, {
                    file: this.createFileState(),
                    status: "error_size",
                    comment: "",
                    editing: false
                });
                return;
            }

            this.setState(id, {
                file: this.createFileState({
                    data: file,
                    name: file.name,
                    size: $.FileUtils.formatFileSize(file.size),
                    text: "Файл прикреплен"
                }),
                status: "uploaded",
            });

            $.AlertManager.showInfo(
                `Документ <span class="huy">“${$("<span>").text(file.name).html()}”</span> загружен и готов к отправке`,
                'Документ готов к отправке'
            );
        },

        handleSaveComment(id) {
            const $card = this.getCard(id);
            const text = $card.find("[data-role='comment-input']").val().trim();

            this.setState(id, {
                comment: text,
                editing: false
            });
        },

        async handleSubmit() {
            const uploadPromises = [];

            this.cards.forEach((state, id) => {
                const file = state.file;

                if (!file || !file.data || state.status === "success") return;

                const formData = new FormData();
                formData.append("file", file.data);
                formData.append("item_id", id);
                formData.append("comment", state.comment || "");

                this.setState(id, {
                    file: { ...file, text: "Загрузка..." },
                    status: "loading",
                });

                const p = $.fRequest({
                    url: "/api/supplier/docflow/request/file/upload/",
                    global: false,
                    data: formData,
                    button: this.$submitRequest,
                    onSuccess: () => {
                        this.setState(id, {
                            file: { ...file, text: "Файл загружен" },
                            status: "success",
                        });
                        return false;
                    },
                    onError: (reply) => {
                        this.setState(id, {
                            file: { ...file, text: reply.message },
                            status: "error",
                        });
                        return false;
                    }
                }).catch(() => {
                    this.setState(id, {
                        file: { ...file, text: "Ошибка сервера" },
                        status: "error",
                    });
                });

                uploadPromises.push(p);
            });

            await Promise.all(uploadPromises);
            const hasError = [...this.cards.values()].some(
                state => state.status === "error"
            );
            if (hasError)
                return;


            $.DialogManager.confirm({
                type: 'success',
                title: 'Вы уверены, что хотите отправить заявку на одобрение?',
                confirmText: 'Отправить',
                width: 560,
                ajaxSubmitUrl: '/api/supplier/docflow/request/submit/',
                ajaxSubmitData: {id: this.id},
                onConfirm: () => {
                    $.Cabinet.htmxReload();
                }
            });

        },

        async handleCancel(){
            $.DialogManager.confirm({
                type: 'destruct',
                title: 'Вы уверены, что хотите отозвать заявку на одобрение?',
                confirmText: 'Отозвать',
                width: 560,
                ajaxSubmitUrl: '/api/supplier/docflow/request/cancel/',
                ajaxSubmitData: {id: this.id},
                onConfirm: () => {
                    $.Cabinet.htmxReload();
                }
            });
        },

        renderCard(id) {
            const state = this.cards.get(id);
            const $card = this.getCard(id);

            const $content = $card.find(".provider-content");
            const $footer = $card.find(".footer-actions");

            const perms = this.getPermissions(state.status);

            const status = this.getStatusFromFile(state.file, state.status);
            const $badge = $card.find(".status.badge");
            if (status.text && $badge.hasClass("badge--shared")) {
                $badge.removeClass("warning success error brand").addClass(status.type);
                $badge.find(".badge__text").text(status.text);
            } else if (status.text) {
                $badge.text(status.text).attr("data-status", status.type);
            }

            $content.empty();
            $footer.empty();

            if (state.file && (state.file.data || state.file.name)) {
                $content.append(this.renderFile(state.file, state.status, perms));
            }

            if (state.editing && perms.comment) {
                $content.append(this.renderEditor(state.comment));
            } else if (state.comment) {
                $content.append(this.renderComment(state.comment));
            }

            this.renderFooter($footer, state, perms);
        },

        renderFooter($footer, state, perms) {
            if (perms.edit && !(state.file.data || state.file.name)) {
                $footer.append(`
                <button class="button secondary" data-action="attach">
                    <svg><use href="#icon-paper-clip"></use></svg>
                    Прикрепить документ
                </button>
            `);
                return;
            }

            if (state.editing && perms.comment) {
                $footer.append(`
                    <button class="button secondary" data-action="cancel-comment">Отменить</button>
                    <button class="button primary" data-action="save-comment">Готово</button>
                `);
                return;
            }

            if (perms.comment) {
                if (state.comment) {
                    $footer.append(`
                        <button class="button secondary" data-action="edit-comment">
                            <svg><use href="#icon-pencil"></use></svg>
                            Редактировать комментарий
                        </button>
                    `);
                } else {
                    $footer.append(`
                        <button class="button secondary" data-action="add-comment">
                            <svg><use href="#icon-plus"></use></svg>
                            Добавить комментарий
                        </button>
                    `);
                }
            }
        },

        renderFile(file, status, perms) {
            const isLoading = status === "loading";

            const $file = $(`
                <div class="file-item ${status}">
                    <span class="file-left">
                        <span class="file-ext icon square">
                            <svg><use href="#icon-document-text"></use></svg>
                        </span>
        
                        <div class="file-info">
                            <span class="file-name"></span>
        
                            <span class="file-meta">
                                <span class="file-status"></span>
                                ${isLoading ? "" : `<span class="file-size">• ${file.size}</span>`}
                            </span>
                        </div>
                    </span>
        
                    <div class="file-actions">
                        ${perms.view ? `
                            <button class="file-preview button secondary" data-action="preview-file">
                                <svg><use href="#icon-eye"></use></svg>
                            </button>` : ""}
        
                        ${perms.edit ? `
                            <button class="file-replace button secondary" data-action="replace-file">
                                <svg><use href="#icon-arrow-rounded-square"></use></svg>
                            </button>
                            <button class="file-remove button secondary" data-action="remove-file">
                                <svg><use href="#icon-x-mark"></use></svg>
                            </button>` : ""}
                    </div>
                </div>
            `);
            $file.find(".file-name").text(file.name);
            $file.find(".file-status").text(file.text);
            return $file;
        },

        renderEditor(text) {
            return $(`
            <div class="comment-editor">
                <div class="input-box">
                    <input class="input" type="text" data-role="comment-input">
                </div>
            </div>
        `).find("input").val(text).end();
        },

        renderComment(text) {
            return $(`
            <div class="comment-block">
                <span class="comment-title">Комментарий к предоставленному документу</span>
                <span class="comment-text"></span>
            </div>
        `).find(".comment-text").text(text).end();
        },


        getCard(id) {
            return this.$root.find(`[data-id="${id}"]`);
        },

        getStatusFromFile(file, status) {
            switch (status) {
                case "empty":            return { type: "warning", text: "Ожидает документ" };
                case "uploaded":         return { type: "success", text: "Готов к отправке" };
                case "loading":          return { type: "",        text: "Загрузка" };
                case "success":          return { type: "success", text: "Документ загружен" };
                case "error_format":     return { type: "error",   text: "Ошибка формата" };
                case "error_size":       return { type: "error",   text: "Ошибка размера" };
                case "error":            return { type: "error",   text: "Ошибка загрузки" };
                case "rejected":
                case "server_edit":      return {};
                case "server_locked":    return {};
                default:                 return { type: "warning", text: "Ожидает документ" };
            }
        },

        getFileFromDialog() {
            return new Promise((resolve) => {
                const dialog = new $.DialogManager({
                    url: "/cabinet/supplier/request/form/file/attach/",
                    width: "600px",

                    onOpen: ($container) => {
                        const $form = $container.find("form");
                        const uploader = new $.FileUploader($form.find(".js-file-upload"));

                        $form.on("submit", (e) => {
                            e.preventDefault();
                            const file = uploader.getFile();
                            dialog.close();
                            resolve(file || null);
                        });
                    }
                });
            });
        }
    });

    $.Cabinet.registerPage('tenders', {
        root: null,
        search: '',
        requestId: 0,

        init: function (root) {
            if (this.root === root) return;
            this.root = root;
            this.search = '';
            this.bindEvents();
            this.loadList();
        },

        loadList: function () {
            const self = this;
            const root = this.root;
            const $root = $(root);
            const requestId = ++this.requestId;
            $root.find('.js-tenders-loading, .js-tenders-error').remove();
            $root.find('.js-tenders-list, .js-tenders-empty').hide();
            const $loading = $('<div class="js-tenders-loading">').text('Загрузка тендеров...');
            const $error = $('<div class="js-tenders-error" role="alert">').hide();
            $root.find('.js-tenders-list').before($loading, $error);

            return $.fRequest({
                url: '/api/supplier/tender/list/',
                method: 'GET',
                data: {search: this.search, type: $root.find('.js-tenders-type').val()},
                showMessages: false,
                onSuccess: function (reply) {
                    if (requestId !== self.requestId || self.root !== root || !document.documentElement.contains(root)) return;
                    $loading.remove();
                    $error.remove();
                    self.renderList(Array.isArray(reply.items) ? reply.items : []);
                    self.updateListState();
                },
                onError: function (reply) {
                    if (requestId !== self.requestId || self.root !== root || !document.documentElement.contains(root)) return;
                    $loading.remove();
                    $error.text(reply.message || 'Не удалось загрузить тендеры').show();
                }
            });
        },

        renderList: function (items) {
            const $list = $(this.root).find('.js-tenders-list').empty();
            const formatDate = function (value, withTime) {
                const match = String(value || '').match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/);
                if (!match || match[1] === '0000') return '—';
                return match[3] + '.' + match[2] + '.' + match[1] + (withTime && match[4] ? ' в ' + match[4] + ':' + match[5] : '');
            };
            items.forEach(function (item) {
                const type = item.type || {};
                const status = item.status || {};
                const isPrequal = type.code === 'prequalification';
                const $card = $(
                    '<article class="supplier-tender-card"><div class="supplier-tender-card__main">' +
                    '<div class="supplier-tender-card__info"><div class="supplier-tender-card__date-row"><div class="supplier-tender-card__date-info">' +
                    '<span class="supplier-tender-card__date js-date"></span><span class="supplier-tender-card__date-dot js-category-dot" aria-hidden="true"></span><span class="supplier-tender-card__date js-category"></span></div>' +
                    '<span class="badge badge--shared badge--medium js-status"></span></div><div class="supplier-tender-card__heading"><div class="supplier-tender-card__titles">' +
                    '<h3 class="supplier-tender-card__title"></h3><div class="supplier-tender-card__number"></div></div><div class="supplier-tender-card__tags"></div></div></div>' +
                    '<div class="supplier-tender-card__place"><div class="supplier-tender-card__place-row js-city-row"><span class="supplier-tender-card__place-label">Город:</span> <span class="supplier-tender-card__place-value js-city"></span></div>' +
                    '<div class="supplier-tender-card__place-row supplier-tender-card__place-row--org"><div class="supplier-tender-card__org"><span class="supplier-tender-card__place-label">Организатор:</span> <span class="supplier-tender-card__place-value js-organizer"></span></div></div></div></div>' +
                    '<div class="supplier-tender-card__side"><div class="supplier-tender-card__offer"><div class="supplier-tender-card__price"><span class="supplier-tender-card__side-label">Начальная цена контракта</span><span class="supplier-tender-card__price-value"></span></div>' +
                    '<div class="supplier-tender-card__deadline"><span class="supplier-tender-card__side-label">Окончание приема заявок</span><div class="supplier-tender-card__deadline-row"><span class="supplier-tender-card__deadline-value"></span></div></div></div>' +
                    '<button type="button" class="supplier-tender-card__fav" aria-label="Добавить в избранное"><svg aria-hidden="true"><use href="#icon-star"></use></svg></button></div></article>'
                );
                $card.attr({
                    'data-id': parseInt(item.id, 10) || 0,
                    'data-type': type.code || '',
                    'data-url': item.url
                });
                $card.find('.js-date').text('Дата публикации: ' + formatDate(item.published_at, false));
                const categories = item.categories || [];
                const categoryLabel = categories.length === 1 ? 'Категория: ' : 'Категории: ';
                $card.find('.js-category').text(categoryLabel + categories.join(', ')).toggle(categories.length > 0);
                $card.find('.js-category-dot').toggle(categories.length > 0);
                $card.find('.js-status').addClass(['neutral', 'disabled', 'success', 'brand', 'info', 'warning', 'error'].includes(status.tone) ? status.tone : 'info').text(status.name || '—');
                $card.find('.supplier-tender-card__title').text(item.title || 'Без названия');
                $card.find('.supplier-tender-card__number').text((type.name || 'Тендер') + (item.number ? ' №' + item.number : ''));
                const requirements = [];
                if (!isPrequal && Number(item.requires_prequalification)) requirements.push('Требуется предварительная квалификация');
                if (!isPrequal && Number(item.approval_required)) requirements.push('Требуется одобрение поставщика');
                requirements.forEach(function (requirement) {
                    const $badge = $('<span class="badge badge--shared badge--medium neutral badge--tag badge--outline"><span class="badge__leading" aria-hidden="true"><svg><use href="#icon-alert"></use></svg></span><span class="badge__text"></span></span>');
                    $badge.find('.badge__text').text(requirement);
                    $card.find('.supplier-tender-card__tags').append($badge);
                });
                $card.find('.js-city-row, .supplier-tender-card__price').toggle(!isPrequal);
                $card.find('.js-city').text(item.city || '—');
                const organizer = item.organizer_type && item.organizer
                    ? item.organizer_type + ' "' + item.organizer + '"'
                    : item.organizer || '—';
                $card.find('.js-organizer').text(organizer);
                const totalPrice = Number(item.total_price_with_vat);
                $card.find('.supplier-tender-card__price-value').text(!Number(item.hide_initial_price) && totalPrice > 0 ? totalPrice.toLocaleString('ru-RU', {maximumFractionDigits: 2}) + ' ₽' : 'Не указан');
                $card.find('.supplier-tender-card__deadline-value').text(formatDate(item.end_at, true));
                $list.append($card);
            });
        },

        bindEvents: function () {
            const self = this;
            const $root = $(this.root);

            let searchTimer = null;
            const $reset = $root.find('.js-tenders-filters-reset');
            const $search = $root.find('.js-tenders-search');
            const $type = $root.find('.js-tenders-type');
            const reload = function () {
                if (self.root !== $root[0]) return;
                self.search = String($search.val() || '').trim();
                $reset.prop('disabled', !self.search && !$type.val());
                self.loadList();
            };
            $search.on('input', function () {
                clearTimeout(searchTimer);
                searchTimer = setTimeout(reload, 200);
            });
            $type.on('change', function () {
                clearTimeout(searchTimer);
                reload();
            });
            $reset.on('click', function () {
                clearTimeout(searchTimer);
                $search.val('');
                $type.val('');
                reload();
            });

            $root.find('.js-tenders-list').on('click', '.supplier-tender-card__fav', function (event) {
                event.preventDefault();
                event.stopPropagation();
            }).on('click', '.supplier-tender-card', function () {
                if (this.dataset.url) window.location.href = this.dataset.url;
            });
        },

        updateListState: function () {
            const $root = $(this.root);
            const hasItems = $root.find('.supplier-tender-card').length > 0;
            $root.find('.js-tenders-list').toggle(hasItems);
            $root.find('.js-tenders-empty').toggle(!hasItems);
            if (hasItems) return;

            let title = 'Нет доступных тендеров';
            let description = 'Здесь появятся открытые запросы цен в приёме заявок и закрытые, куда вас пригласили.';
            if (this.search || $root.find('.js-tenders-type').val()) {
                title = 'Ничего не найдено';
                description = 'Измените название, номер или тип процедуры.';
            }
            $root.find('.js-tenders-empty-title').text(title);
            $root.find('.js-tenders-empty-des').text(description);
        }
    });

    $.Cabinet.registerPage('prequal', {
        init: function (root) {
            const url = new URL(window.location.href);
            if (url.searchParams.get('application_submitted') === '1') {
                url.searchParams.delete('application_submitted');
                window.history.replaceState(window.history.state, '', url);
                $.AlertManager.showSuccess('Заявка подана');
            }

            new TabsManager({
                container: $(root).find('.js-prequal-tabs'),
                defaultTab: 'notice',
                contentScope: '.tabs-content',
                hashSync: true
            });
        }
    });

    $.Cabinet.registerPage('prequal-participation', {
        init: function (root) {
            this.bindEvents($(root).find('.js-prequal-application-form'));
        },

        bindEvents: function ($form) {
            const self = this;
            $form.off('.prequalApplication').on('change.prequalApplication', '.js-prequal-document-file', function () {
                self.showSelectedFile(this);
            }).on('submit.prequalApplication', function (event) {
                event.preventDefault();
                self.submitApplication(this);
            });
        },

        showSelectedFile: function (input) {
            const file = input.files && input.files[0];
            $(input).closest('.form-item__file')
                .find('.js-prequal-document-filename').text(file ? file.name : '');
        },

        submitApplication: function (form) {
            const $form = $(form);
            const $button = $form.find('[type="submit"]');
            if ($button.prop('disabled')) return;

            $.fRequest({
                url: form.action,
                method: 'POST',
                data: new FormData(form),
                button: $button,
                onSuccess: function () {
                    window.location.replace($form.attr('data-notice-url') + '?application_submitted=1');
                    return false;
                },
                onError: function (reply) {
                    return reply.message || 'Не удалось подать заявку';
                }
            }).catch(function () {
                $.AlertManager.showError('Не удалось подать заявку');
            });
        }
    });

    $.Cabinet.registerPage('tender', {
        root: null,
        tenderId: 0,
        busy: false,
        tabs: null,

        init: function (root) {
            this.root = root;
            this.tenderId = parseInt(root.getAttribute('data-id') || '0', 10) || 0;
            this.busy = false;
            this.tabs = new TabsManager({
                container: $(root).find('.js-tender-tabs'),
                defaultTab: 'notice',
                classes: { btn: '.tender-page__tabs .tab-btn' },
                contentScope: '.tabs-content',
                onChange: function () {}
            });
            this.bindEvents();
        },

        bindEvents: function () {
            const self = this;
            const $root = $(this.root);

            $root.on('click', '.js-supplier-tender-fav', function (event) {
                event.preventDefault();
            });



            $root.on('click', '.js-supplier-ask-question', function (event) {
                event.preventDefault();
                const tab = String(this.getAttribute('data-tab') || 'questions');
                const $tab = $root.find('.js-tender-tabs .tab-btn[data-tab="' + tab + '"]').first();
                if ($tab.length && self.tabs) {
                    self.tabs.showTab(tab);
                    if (window.location.hash !== '#' + tab) {
                        window.location.hash = tab;
                    }
                }
            });

            $root.on('click', '.js-supplier-aside-withdraw', function () {
                if (self.busy) {
                    return;
                }
                if (window.confirm('Отозвать заявку?')) {
                    self.withdraw();
                }
            });
        },

        setBusy: function (on) {
            this.busy = !!on;
            $(this.root).find('.js-supplier-aside-withdraw')
                .toggleClass('loading', this.busy)
                .prop('disabled', this.busy);
        },

        showMsg: function (text, isError) {
            const $msg = $(this.root).find('.js-supplier-aside-msg');
            if (!$msg.length) {
                return;
            }
            if (!text) {
                $msg.prop('hidden', true).text('');
                return;
            }
            $msg
                .toggleClass('is-error', !!isError)
                .text(text)
                .prop('hidden', false);
        },

        withdraw: function () {
            const self = this;
            if (this.busy || this.tenderId <= 0) {
                return;
            }

            this.setBusy(true);
            this.showMsg('');

            $.fRequest({
                url: '/api/supplier/tender/' + this.tenderId + '/withdraw/',
                method: 'POST',
                showMessages: true,
                data: {},
                onSuccess: function () {
                    window.location.reload();
                },
                onError: function (reply) {
                    self.setBusy(false);
                    self.showMsg((reply && reply.message) || 'Не удалось отозвать', true);
                }
            }).catch(function () {
                self.setBusy(false);
            });
        }
    });
    $.Cabinet.registerPage('tender-application', {
        init: function (root) {
            const tenderId = parseInt(root.getAttribute('data-id') || '0', 10);
            const $root = $(root);
            let busy = false;
            const $tabs = $root.find('.js-supplier-application-tabs');
            const firstTab = String($tabs.find('.tab-btn').first().data('tab') || '');
            this.tabs = new TabsManager({
                container: $tabs,
                defaultTab: firstTab,
                contentScope: '.supplier-application__content'
            });
            const $positions = $root.find('.js-application-position');
            let net = 0;
            let vat = 0;
            let pricesComplete = true;
            let vatComplete = true;
            $positions.each(function () {
                const quantity = this.dataset.quantity;
                const price = this.dataset.price;
                const rate = this.dataset.vat.trim().toLowerCase();
                const match = rate.match(/^(\d+(?:[.,]\d+)?)\s*%?$/);
                const percent = ['без ндс', 'безндс', 'no_vat', 'without_vat', 'none'].includes(rate)
                    ? 0 : (match ? Number(match[1].replace(',', '.')) : NaN);
                if (!Number.isFinite(percent) || percent > 100) vatComplete = false;
                if (quantity === '' || price === '') {
                    pricesComplete = false;
                    return;
                }
                const amount = Math.round(Number(quantity) * Number(price) * 100);
                net += amount;
                if (Number.isFinite(percent) && percent <= 100) vat += Math.round(amount * percent / 100);
            });
            const format = value => (value / 100).toLocaleString('ru-RU', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + ' ₽';
            if (pricesComplete) $root.find('.js-application-total-net').text(format(net));
            if (pricesComplete && vatComplete) {
                $root.find('.js-application-total-vat').text(format(vat));
                $root.find('.js-application-total-gross').text(format(net + vat));
            }
            $root.find('.js-application-prices-incomplete').prop('hidden', pricesComplete);
            $root.find('.js-application-vat-incomplete').prop('hidden', !pricesComplete || vatComplete);
            $root.off('.tenderApplication').on('click.tenderApplication', '.js-application-copy', function (event) {
                event.preventDefault();
                const $button = $(this);
                const value = String(this.getAttribute('data-copy') || '');
                const label = String(this.getAttribute('aria-label') || 'Скопировать');
                const copied = function () {
                    $button.addClass('is-copied').attr('aria-label', 'Скопировано').attr('title', 'Скопировано');
                    window.setTimeout(function () {
                        $button.removeClass('is-copied').attr('aria-label', label).attr('title', label);
                    }, 1500);
                };
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(value).then(copied).catch(function () {
                        window.prompt('Скопируйте значение', value);
                    });
                } else {
                    window.prompt('Скопируйте значение', value);
                }
            }).on('click.tenderApplication', '.js-application-withdraw', function () {
                if (busy || !tenderId || !window.confirm('Отозвать заявку?')) {
                    return;
                }
                const $button = $(this);
                const $error = $button.closest('.supplier-application__aside').find('.js-application-error');
                const fail = function (reply) {
                    busy = false;
                    $button.prop('disabled', false).removeClass('loading');
                    $error.text((reply && reply.message) || 'Не удалось отозвать заявку').prop('hidden', false);
                };
                busy = true;
                $button.prop('disabled', true).addClass('loading');
                $error.prop('hidden', true).text('');
                $.fRequest({
                    url: '/api/supplier/tender/' + tenderId + '/withdraw/',
                    method: 'POST',
                    showMessages: false,
                    data: {},
                    onSuccess: function () { window.location.reload(); },
                    onError: fail
                }).catch(fail);
            });
        }
    });
    $.Cabinet.registerPage('participation', {
        init: function (root) {
            if (this.root === root) return;
            this.root = root;
            this.api = '/api/supplier/tender/' + encodeURIComponent(root.dataset.id);
            this.$criteria = $(root).find('.js-participation-criteria');
            this.$continue = $(root).find('.js-participation-save-next');
            this.approval = null;
            this.proposalDocuments = null;
            this.savedProposalDocuments = [];
            this.requiresDocuments = false;
            this.canEdit = false;
            this.criteriaChanged = false;
            this.saving = false;
            this.pendingUploads = 0;
            this.requestId = 0;
            this.bindEvents();
            this.proposalTabs = new TabsManager({
                container: $(root).find('.js-participation-proposal'),
                contentScope: '.tabs-content',
                defaultTab: 'positions',
                hashSync: false,
                onChange: ({tab, prevTab}) => {
                    if (prevTab && tab !== prevTab) this.loadStep('proposal', true);
                }
            });
            this.loadStep(root.dataset.currentStep);
        },

        bindEvents: function () {
            const self = this;
            $(this.root).off('.participation')
                .on('click.participation', '[data-target-step]', function () {
                    self.loadStep(this.dataset.targetStep);
                })
                .on('click.participation', '.js-participation-back', function () {
                    self.loadStep($(self.root).find('[aria-current=step]').prev().data('step'));
                })
                .on('input.participation change.participation', '.js-participation-criterion-value, .js-participation-criterion-confirmed', function () {
                    self.criteriaChanged = true;
                    self.updateActions();
                })
                .on('change.participation', '.js-participation-criterion-file', function () {
                    self.uploadCriterionFile(this);
                })
                .on('click.participation', '.js-participation-submit', function () {
                    self.submitProposal(this);
                })
                .on('click.participation', '.js-position-comment', function () {
                    self.openPositionComment($(this).closest('tr'));
                })
                .on('input.participation', '.js-position-price', () => this.updateProposalTotals())
                .on('change.participation', '.js-position-vat', () => this.updateProposalTotals())
                .on('click.participation', '.js-apply-vat', () => {
                    const $positions = $(this.root).find('.proposal-positions');
                    $positions.find('.js-position-vat').val($positions.find('.js-all-vat').val()).trigger('change.select2');
                    this.updateProposalTotals();
                })
                .on('click.participation', '.js-participation-save-next', function () {
                    if (this.disabled) return;
                    if (self.step === 'criteria') return self.saveCriteria();
                    if (self.step !== 'approval' || self.saving) return;
                    if (self.approved) return self.loadStep('proposal');
                    self.saving = true;
                    self.approval.handleSubmit().finally(() => {
                        self.saving = false;
                        self.approval?.onChange();
                    });
                });
        },

        updateProposalStep() {
            const $steps = $(this.root).find('.js-participation-steps [data-step]');
            const locked = $steps.not('[data-step="proposal"]').not('.is-completed').length > 0;
            $steps.filter('[data-step="proposal"]').toggleClass('is-locked', locked)
                .find('button').prop('disabled', locked);
        },

        loadStep: function (step, switchingSection = false) {
            if (this.saving || this.pendingUploads) return;
            const root = this.root;
            const $root = $(root);
            const $panels = $root.find('[data-participation-panel]');
            const $panel = $panels.filter(function () {
                return this.dataset.participationPanel === step;
            });
            if (!$panel.length || (step === 'proposal' && $root.find('[data-step="proposal"]').hasClass('is-locked'))) return;

            const section = step === 'proposal' ? this.proposalTabs.currentTab : null;
            this.step = step;
            const requestId = ++this.requestId;
            const $status = $root.find('.js-participation-status');
            const $content = $panel.find('.js-participation-content');

            this.canEdit = false;
            this.updateActions();
            const $submit = $root.find('.js-participation-submit');
            $submit.prop('disabled', true);
            if (!switchingSection) $submit.prop('hidden', true);
            const $list = $panel.find('.tab-content:not([hidden]) .js-proposal-list');
            $status.text($status.data('loading')).prop('hidden', false);
            if (switchingSection) $list.closest('.tab-content').children().prop('hidden', true);
            else $content.prop('hidden', true);
            $panels.prop('hidden', true);
            $panel.prop('hidden', false);
            $root.find('.js-participation-steps [data-step]').removeAttr('aria-current').removeClass('is-current').filter(function () {
                return this.dataset.step === step;
            }).attr('aria-current', 'step').addClass('is-current');
            $root.find('.js-participation-back').prop('hidden', !$root.find('[aria-current=step]').prev().length);

            return $.fRequest({
                url: this.api + '/participation/',
                method: 'POST',
                global: false,
                data: section ? {step, section} : {step},
                showMessages: false,
                onSuccess: reply => {
                    if (root !== this.root || !root.isConnected || requestId !== this.requestId) return;
                    $status.text(reply.available ? '' : $status.data('blocked')).prop('hidden', reply.available);
                    $content.prop('hidden', !reply.available);
                    $submit.prop('hidden', step !== 'proposal' || !reply.available);
                    if (reply.available && step === 'proposal') {
                        this.renderProposal(reply, section, $list);
                        $submit.prop('disabled', false);
                    }
                    if (reply.available && step === 'criteria') this.renderCriteria(reply);
                    if (reply.available && step === 'approval') this.renderApproval(reply);
                },
                onError: reply => {
                    if (root !== this.root || !root.isConnected || requestId !== this.requestId) return;
                    $status.text(reply.message).prop('hidden', false);
                }
            }).catch(function () {});
        },

        renderProposal(reply, section, $list) {
            $list.closest('.tab-content').children().prop('hidden', false);
            if (section === 'documents') {
                const template = this.root.querySelector('.js-participation-document-template');
                const pending = this.proposalDocuments?.cards;
                const saved = new Map((reply.saved_documents || []).map(row => [row.tender_document_id, row]));
                $list.empty().off('click', '[data-action]');
                if (!reply.documents.length) $list.text($list.data('empty'));
                reply.documents.forEach((document, index) => {
                    const $card = $(template.content.firstElementChild.cloneNode(true));
                    const answer = saved.get(document.id);
                    const file = answer?.file_link_id ? {name: answer.file_name, size: answer.file_size} : null;
                    $card.attr('data-id', document.id).attr('data-state', JSON.stringify({
                        status: true, file, comment: answer?.comment
                    })).data('required', !!document.is_required);
                    if (file) $card.data('saved-document', answer);
                    $card.find('.numb').text((index + 1) + '.');
                    const $name = $card.find('.content-title .text-p2').text(document.name);
                    if (document.is_required) $name.append('<span class="prequal-parameter__required" aria-label="Обязательный документ"> *</span>');
                    if (document.description) {
                        $card.find('.comment-title').text('Описание');
                        $card.find('.comment-text').text(document.description);
                    } else {
                        $card.find('.comment-block').remove();
                    }
                    if (document.file_link_id) {
                        $card.find('a').attr('href', this.api + '/documents/download/?scope=template&document_id=' + document.id);
                    } else {
                        $card.find('a').css('visibility', 'hidden');
                    }
                    $list.append($card);
                });
                const documents = this.proposalDocuments = Object.create($.Cabinet.pages.request);
                documents.getStatusFromFile = function (file, status) {
                    if (status === 'empty' || status === 'uploaded') return {type: 'warning', text: 'Ожидает отправки'};
                    return $.Cabinet.pages.request.getStatusFromFile(file, status);
                };
                const thisApi = this.api;
                documents.init($list[0]);
                $list.find('[data-doc]').each(function () {
                    const $card = $(this);
                    const answer = $card.data('saved-document');
                    if (!answer) return;
                    const id = $card.data('id');
                    const file = documents.cards.get(id).file;
                    file.linkId = answer.file_link_id;
                    file.url = thisApi + '/applications/' + answer.application_id + '/documents/' + answer.id + '/file/';
                });
                pending?.forEach((state, id) => {
                    if (documents.cards.has(id)) documents.setState(id, state);
                });
                return;
            }

            const template = $list.closest('.proposal-positions__scroll').find('template')[0];
            const $positions = $list.closest('.proposal-positions');
            this.requiresDocuments = reply.requires_documents;
            this.savedProposalDocuments = reply.saved_documents || [];
            const savedItems = new Map((reply.saved_items || []).map(row => [row.tender_item_id, row]));
            $positions.find('.js-proposal-analogues').prop('hidden', !reply.allow_analogues);
            const previous = new Map();
            $list.find('tr[data-item-id]').each(function () {
                previous.set(this.dataset.itemId, this);
            });
            $list.find('.select2-hidden-accessible').select2('destroy');
            $list.children().detach();
            if (!reply.items.length) {
                $('<tr><td colspan="7"></td></tr>').appendTo($list).find('td').text($list.data('empty'));
            }
            reply.items.forEach((item, index) => {
                const existing = previous.get(String(item.id));
                const $row = $(existing || template.content.firstElementChild.cloneNode(true));
                const saved = savedItems.get(item.id);
                if (!existing && saved) {
                    $row.find('.js-position-price').val(saved.price_per_unit);
                    const $vat = $row.find('.js-position-vat');
                    if (saved.vat_rate && !$vat.find('option').toArray().some(option => option.value === saved.vat_rate)) {
                        $vat.append(new Option(saved.vat_rate, saved.vat_rate));
                    }
                    if (saved.vat_rate) $vat.val(saved.vat_rate);
                    if (saved.comment) {
                        const $preview = $row.find('.js-position-comment-text');
                        $preview.text(saved.comment).attr('title', saved.comment).prop('hidden', false);
                        $preview.siblings('.js-position-comment').prop('hidden', true);
                    }
                }
                $row.attr('data-item-id', item.id).data('quantity', Number(item.qty));
                $row.find('.js-position-number').text(index + 1);
                $row.find('.js-proposal-name').text(item.name || '—');
                $row.find('.js-position-quantity').text(item.qty == null ? '—' : Number(item.qty).toLocaleString('ru-RU'));
                $row.find('.js-position-unit').text(item.unit || '—');
                $list.append($row);
            });
            $positions.find('select:not(.select2-hidden-accessible)').select2({
                minimumResultsForSearch: Infinity,
                width: '100%'
            });
            this.updateProposalTotals();
        },

        async submitProposal(button) {
            if (this.saving || button.disabled || this.step !== 'proposal') return;
            const root = this.root;
            const $proposal = $(root).find('.js-participation-proposal');
            const items = $proposal.find('tr[data-item-id]').map(function () {
                const $row = $(this);
                return {
                    tender_item_id: this.dataset.itemId,
                    price_per_unit: $row.find('.js-position-price').val().replace(/\s/g, '').replace(',', '.'),
                    vat_rate: $row.find('.js-position-vat').val(),
                    comment: $row.find('.js-position-comment-text').text()
                };
            }).get();
            if (!items.length || items.some(item => !/^\d{1,16}(?:\.\d{1,2})?$/.test(item.price_per_unit) || Number(item.price_per_unit) <= 0)) {
                this.proposalTabs.showTab('positions');
                return $.AlertManager.showError('Укажите положительную цену по каждой позиции с точностью до копеек');
            }

            const documents = this.proposalDocuments;
            if (!documents && this.requiresDocuments) {
                this.proposalTabs.showTab('documents');
                return $.AlertManager.showError('Загрузите обязательные документы');
            }
            for (const [id, state] of documents?.cards || []) {
                if (state.editing || state.status.startsWith('error') || (documents.getCard(id).data('required') && !state.file.data && !state.file.linkId)) {
                    this.proposalTabs.showTab('documents');
                    return $.AlertManager.showError(state.editing ? 'Завершите редактирование комментария' : 'Проверьте прикреплённые документы');
                }
            }

            this.saving = true;
            $proposal.prop('inert', true);
            $(button).addClass('loading').prop('disabled', true);
            const api = this.api;
            try {
                const attachments = documents ? [] : this.savedProposalDocuments.map(row => ({
                    tender_document_id: row.tender_document_id,
                    file_link_id: row.file_link_id,
                    comment: row.comment
                }));
                for (const [id, state] of documents?.cards || []) {
                    const file = state.file;
                    if (!file.data && !file.linkId) continue;
                    if (!file.linkId) {
                        const data = new FormData();
                        data.append('file', file.data);
                        const reply = await $.fRequest({
                            url: api + '/file/upload/',
                            method: 'POST',
                            global: false,
                            data,
                            onSuccess: () => false
                        });
                        if (root !== this.root || !root.isConnected || !reply.file_link_id) return;
                        file.linkId = reply.file_link_id;
                    }
                    attachments.push({tender_document_id: id, file_link_id: file.linkId, comment: state.comment});
                }
                await $.fRequest({
                    url: api + '/submit/',
                    method: 'POST',
                    global: false,
                    data: {items, documents: attachments},
                    onSuccess: reply => {
                        if (root === this.root && root.isConnected) window.location.replace(reply.application_url);
                        return false;
                    }
                });
            } catch (error) {
                $.AlertManager.showError('Не удалось подать предложение');
            } finally {
                if (root === this.root) {
                    this.saving = false;
                    $proposal.prop('inert', false);
                    $(button).removeClass('loading').prop('disabled', false);
                }
            }
        },

        openPositionComment($row) {
            const $preview = $row.find('.js-position-comment-text');
            const comment = $preview.text();
            const dialog = new $.DialogManager({
                title: 'Добавить комментарий к позиции',
                width: 424,
                content: $(this.root).find('.js-position-comment-form').html(),
                onOpen($container) {
                    $container.find('.js-position-name').text($row.find('.js-proposal-name').text());
                    const $submit = $container.find('[type="submit"]');
                    if (comment) $submit.text('Сохранить');
                    const $input = $container.find('textarea').val(comment).on('input', function () {
                        $(this).siblings('.char-counter').text(this.value.length + '/' + this.maxLength);
                        $submit.prop('disabled', !this.value.trim());
                    }).trigger('input').trigger('focus');
                    $container.find('form').on('submit', event => {
                        event.preventDefault();
                        const text = $input.val().trim();
                        if (!text) return;
                        $preview.text(text).attr('title', text).prop('hidden', false);
                        $preview.siblings('.js-position-comment').prop('hidden', true);
                        dialog.close();
                    });
                }
            });
        },

        updateProposalTotals() {
            const $positions = $(this.root).find('.proposal-positions');
            let net = 0;
            let vat = 0;
            $positions.find('tr[data-item-id]').each(function () {
                const $row = $(this);
                const price = Number($row.find('.js-position-price').val().replace(/\s/g, '').replace(',', '.'));
                if (!Number.isFinite(price) || price <= 0) return;
                const amount = price * ($row.data('quantity') || 0);
                const rate = parseFloat($row.find('.js-position-vat').val()) || 0;
                net += amount;
                vat += amount * rate / 100;
            });
            const totals = [net, vat, net + vat];
            $positions.find('.proposal-positions__total dd').each(function (index) {
                this.textContent = totals[index].toLocaleString('ru-RU', {maximumFractionDigits: 2}) + '₽';
            });
        },

        renderApproval(reply) {
            const $documents = $(this.root).find('.js-participation-approval');
            const template = this.root.querySelector('.js-participation-document-template');
            const pending = this.approval?.id === reply.request_id ? this.approval.cards : null;
            this.approved = reply.approved;
            $(this.root).find('.js-participation-steps [data-step="approval"]').toggleClass('is-completed', Boolean(reply.approved));
            this.updateProposalStep();
            $documents.empty().off('click', '[data-action]').data('id', reply.request_id);
            if (!reply.request_items.length) $documents.text('Покупатель пока не добавил документы для одобрения.');
            reply.request_items.forEach((item, index) => {
                const $card = $(document.importNode(template.content.firstElementChild, true));
                $card.attr('data-id', item.id).attr('data-state', JSON.stringify({
                    status: reply.can_submit && item.can_upload,
                    rejected: item.status.code === 'rejected',
                    comment: item.provider_comment,
                    file: item.file
                }));
                $card.find('.numb').text((index + 1) + '.');
                $card.find('.content-title .text-p2').text(item.reviewer_name);
                $card.find('.status').removeClass('warning').addClass(item.status.type)
                    .find('.badge__text').text(item.status.name);
                const $comment = $card.find('.comment-block');
                if (item.rejection_reason) {
                    const $reason = $comment.clone().addClass('revoke');
                    $reason.find('.comment-title').text('Причина отклонения');
                    $reason.find('.comment-text').text(item.rejection_reason);
                    $card.find('.provider-content').before($reason);
                }
                if (item.reviewer_comment) $comment.find('.comment-text').text(item.reviewer_comment);
                else $comment.remove();
                const link = $card.find('a')[0];
                if (item.has_template) link.href = '/api/supplier/docflow/request/template/download/?id=' + item.id;
                else link.style.visibility = 'hidden';
                $documents.append($card);
            });

            const request = this.approval = Object.create($.Cabinet.pages.request);
            request.init($documents[0]);
            request.$submitRequest = null;
            pending?.forEach((state, id) => {
                const card = request.cards.get(id);
                if (card && card.status !== 'server_locked' && state.status === 'uploaded') request.setState(id, state);
            });
            request.onChange = () => {
                if (this.step !== 'approval' || this.approval !== request) return;
                const ready = request.cards.size && [...request.cards.values()].every(card =>
                    !card.editing && ['uploaded', 'server_edit', 'success'].includes(card.status)
                );
                this.$continue.prop({hidden: false, disabled: this.saving || (reply.approved
                    ? $(this.root).find('[data-step="proposal"]').hasClass('is-locked')
                    : !(reply.can_submit && ready))});
            };
            request.onChange();
        },

        renderCriteria: function (reply) {
            this.canEdit = reply.can_edit;
            if (this.canEdit && this.criteriaChanged) {
                this.updateActions();
                return;
            }

            this.criteriaChanged = false;
            this.$criteria.find('.js-participation-criterion-date').each(function () {
                this._flatpickr?.destroy();
            });
            this.$criteria.empty();

            const template = $(this.root).find('.js-participation-criterion-template')[0];
            const answers = new Map(reply.answers.map(answer => [answer.criterion_id, answer]));
            reply.criteria.forEach((criterion, index) => {
                const answer = answers.get(criterion.id) || {};
                const $row = $(template.content.firstElementChild.cloneNode(true));
                const labelId = 'participation-criterion-label-' + criterion.id;

                $row.attr({
                    'data-criterion-id': criterion.id,
                    'data-mandatory': criterion.is_mandatory ? '1' : '0',
                    'data-file-link-id': answer.file_link_id || 0
                });
                $row.find('.tender-form-section__title').attr('id', labelId);
                $row.find('.js-criterion-name').text(criterion.name || 'Критерий');
                $row.find('.js-criterion-required').prop('hidden', !criterion.is_mandatory);
                const $description = $row.find('.js-criterion-description').prop('hidden', !criterion.description);
                if (criterion.description) {
                    criterion.description.split(/\r?\n/).forEach(function (line, lineIndex) {
                        if (lineIndex) $description.append('<br>');
                        $description.append(document.createTextNode(line));
                    });
                }

                const $controls = $row.find('[data-criterion-control]');
                const controlType = ['confirmation', 'file', 'date'].includes(criterion.type) ? criterion.type : 'text';
                $controls.filter(function () {
                    return this.dataset.criterionControl !== controlType;
                }).remove();
                $row.find('input, textarea').attr('aria-labelledby', labelId).prop('disabled', !this.canEdit);
                $row.find('.js-participation-criterion-value').val(answer.value || '');
                $row.find('.js-participation-criterion-confirmed').prop('checked', Boolean(answer.confirmed));
                if (criterion.confirmation_text) $row.find('.js-criterion-confirmation').text(criterion.confirmation_text);

                const $link = $row.find('.js-participation-criterion-file-link');
                if (answer.file_link_id && reply.application_id) {
                    if (answer.file_name) $link.text(answer.file_name);
                    $link.attr('href', this.api + '/applications/' + encodeURIComponent(reply.application_id) + '/criteria/' + encodeURIComponent(criterion.id) + '/file/');
                } else {
                    $link.prop('hidden', true);
                }
                if (index > 0) this.$criteria.append('<div class="divider"></div>');
                this.$criteria.append($row);
            });

            this.$criteria.find('.js-participation-criterion-date').each(function () {
                const label = this.getAttribute('aria-labelledby');
                $.Cabinet.utils.initDatePicker($(this), {
                    dateFormat: 'Y-m-d',
                    altInput: true,
                    altFormat: 'd.m.Y',
                    allowInput: false,
                    onReady: function (dates, dateString, picker) {
                        if (picker.altInput) picker.altInput.setAttribute('aria-labelledby', label);
                    }
                });
            });
            this.updateActions();
        },

        updateActions: function () {
            const incomplete = this.$criteria.find('[data-mandatory="1"]').toArray().some(row => {
                const $row = $(row);
                switch ($row.find('[data-criterion-control]').data('criterion-control')) {
                    case 'confirmation':
                        return !$row.find('.js-participation-criterion-confirmed').is(':checked');
                    case 'file':
                        return !(Number(row.dataset.fileLinkId) > 0);
                    default:
                        return !$row.find('.js-participation-criterion-value').val()?.trim();
                }
            });
            this.$continue.prop({
                hidden: !this.canEdit,
                disabled: !this.canEdit || this.saving || this.pendingUploads > 0 || incomplete
            });
            this.$criteria.find('.js-participation-criterion-file:not(.loading)').prop('disabled', !this.canEdit || this.saving);
        },

        uploadCriterionFile: function (input) {
            const file = input.files[0];
            if (!file || !this.canEdit || this.saving) return;
            const root = this.root;
            const $input = $(input);
            const $row = $input.closest('[data-criterion-id]');
            const data = new FormData();
            data.append('file', file);
            this.pendingUploads++;
            $input.addClass('loading').prop('disabled', true);
            this.updateActions();

            return $.fRequest({
                url: this.api + '/file/upload/',
                method: 'POST',
                data: data,
                onSuccess: reply => {
                    if (root !== this.root || !root.isConnected) return;
                    this.criteriaChanged = true;
                    $row.attr('data-file-link-id', reply.file_link_id);
                    $row.find('.js-participation-criterion-file-name').text(reply.filename);
                    $row.find('.js-participation-criterion-file-link').prop('hidden', true);
                }
            }).catch(function () {}).finally(() => {
                if (root !== this.root || !root.isConnected) return;
                $input.removeClass('loading').val('');
                this.pendingUploads--;
                this.updateActions();
            });
        },

        saveCriteria: function () {
            if (!this.canEdit || this.saving || this.pendingUploads) return;
            const root = this.root;
            const criteria = this.$criteria.find('[data-criterion-id]').map(function () {
                const $row = $(this);
                return {
                    criterion_id: Number(this.dataset.criterionId),
                    value: $row.find('.js-participation-criterion-value').val() || '',
                    confirmed: Number($row.find('.js-participation-criterion-confirmed').is(':checked')),
                    file_link_id: Number(this.dataset.fileLinkId) || null
                };
            }).get();
            let nextStep;
            this.saving = true;
            this.updateActions();

            return $.fRequest({
                url: this.api + '/applications/criteria/save/',
                method: 'POST',
                global: false,
                data: {criteria: criteria},
                onSuccess: reply => {
                    if (root !== this.root || !root.isConnected) return;
                    this.criteriaChanged = false;
                    $(root).find('.js-participation-steps [data-step]').each(function () {
                        const state = reply.steps[this.dataset.step];
                        if (!state) return;
                        $(this).toggleClass('is-completed', Boolean(state.completed));
                    });
                    this.updateProposalStep();
                    nextStep = reply.step;
                }
            }).catch(function () {}).finally(() => {
                if (root !== this.root || !root.isConnected) return;
                this.saving = false;
                this.updateActions();
                if (nextStep) this.loadStep(nextStep);
            });
        }
    });

})(jQuery);
