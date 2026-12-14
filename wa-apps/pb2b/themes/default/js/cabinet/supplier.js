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
                    type: 'GET'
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
            this.$submitRequest = $(".submit-request");
            this.$cancelRequest = $(".cancel-request");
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
                status = "server_edit";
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
                `Документ <span class="huy">“${file.name}”</span> загружен и готов к отправке`,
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
            $card.find(".status.badge")
                .text(status.text)
                .attr("data-status", status.type);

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

            return $(`
                <div class="file-item ${status}">
                    <span class="file-left">
                        <span class="file-ext icon square">
                            <svg><use href="#icon-document-text"></use></svg>
                        </span>
        
                        <div class="file-info">
                            <span class="file-name">${file.name}</span>
        
                            <span class="file-meta">
                                <span class="file-status">${file.text}</span>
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
        },

        renderEditor(text) {
            return $(`
            <div class="comment-editor">
                <div class="input-box">
                    <input class="input" type="text" data-role="comment-input" value="${text}">
                </div>
            </div>
        `);
        },

        renderComment(text) {
            return $(`
            <div class="comment-block">
                <span class="comment-title">Комментарий к предоставленному документу</span>
                <span class="comment-text">${text}</span>
            </div>
        `);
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
                    'data-has-application': item.has_application ? '1' : '0',
                    'data-application-submitted': item.application_status === 'submitted' ? '1' : '0'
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
                const budget = Number(item.budget);
                $card.find('.supplier-tender-card__price-value').text(!Number(item.hide_initial_price) && budget > 0 ? budget.toLocaleString('ru-RU', {maximumFractionDigits: 2}) + ' ₽' : 'Не указан');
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
                const id = parseInt($(this).attr('data-id'), 10) || 0;
                if (id <= 0) return;
                if ($(this).attr('data-type') === 'prequalification') {
                    window.location.href = '/cabinet/supplier/prequal/' + id + '/';
                    return;
                }
                const hasApp = $(this).attr('data-has-application') === '1';
                const submitted = $(this).attr('data-application-submitted') === '1';
                const base = '/cabinet/supplier/tender/' + id + '/';
                window.location.href = hasApp && submitted
                    ? base + 'application/' : base;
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
                const $error = $root.find('.js-application-error');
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
            const $root = $(root);
            const api = '/api/supplier/tender/' + root.dataset.id;
            const applicationUrl = '/cabinet/supplier/tender/' + root.dataset.id + '/application/';
            const $actions = $root.find('.js-participation-save-next, .js-participation-submit');
            const $uploads = $root.find('.js-participation-criterion-file, .js-participation-doc-file');
            const currency = new Intl.NumberFormat('ru-RU', { style: 'currency', currency: 'RUB' });
            let pendingUploads = 0;
            let saving = false;

            function updateActions() {
                $actions.prop('disabled', saving || pendingUploads > 0);
                $uploads.filter(':not(.loading)').prop('disabled', saving);
            }

            function updateLots() {
                const $prices = $root.find('.js-participation-price');
                let cents = 0;
                let vatCents = 0;
                let vatComplete = true;
                $prices.each(function () {
                    const price = this.valueAsNumber;
                    if (!Number.isFinite(price) || price <= 0) return;
                    const row = this.closest('[data-qty]');
                    const amount = Math.round(price * Number(row.dataset.qty) * 100);
                    const vat = row.querySelector('.js-participation-vat').value.trim().toLowerCase();
                    cents += amount;
                    if (['none', 'without', 'without_vat', 'no_vat', 'без ндс', 'безндс'].includes(vat)) return;
                    if (!/^\d+(?:[.,]\d+)?\s*%?$/.test(vat)) {
                        vatComplete = false;
                        return;
                    }
                    const rate = Number(vat.replace('%', '').replace(',', '.'));
                    if (rate > 100) {
                        vatComplete = false;
                        return;
                    }
                    vatCents += Math.round(amount * rate / 100);
                });
                $root.find('.js-participation-lots-total').text(currency.format(cents / 100));
                $root.find('.js-participation-lots-vat').text(vatComplete ? currency.format(vatCents / 100) : '—');
                $root.find('.js-participation-lots-gross').text(vatComplete ? currency.format((cents + vatCents) / 100) : '—');
            }

            function updateDocuments() {
                const $documents = $root.find('.js-participation-doc-row');
                $root.find('.js-participation-docs-summary').text(
                    $documents.filter('.is-ready').length + ' из ' + $documents.length + ' документов готовы к отправке'
                );
            }

            async function request(path, data, errorMessage) {
                let failed = false;
                const reply = await $.fRequest({
                    url: api + path,
                    data: data,
                    showMessages: false,
                    onError: function (response) {
                        failed = true;
                        $.AlertManager.showError(response.message || errorMessage);
                    }
                });
                return failed ? null : reply;
            }

            $root.off('.participation')
                .on('input.participation', '.js-participation-price', updateLots)
                .on('change.participation', '.js-participation-vat', updateLots)
                .on('change.participation', '.js-participation-vat-all', function () {
                    if (!this.value) return;
                    $root.find('.js-participation-vat:enabled').val(this.value);
                    this.value = '';
                    updateLots();
                })
                .on('click.participation', '.js-participation-comment', function () {
                    const button = this;
                    const dialog = new $.DialogManager({
                        title: 'Добавить комментарий к позиции',
                        width: 424,
                        content: $root.find('.js-participation-comment-template').html(),
                        onOpen: function ($container) {
                            const $form = $container.find('form');
                            const $comment = $form.find('textarea');
                            const $counter = $form.find('.char-counter');
                            const $add = $form.find('button[type="submit"]');
                            $form.find('.js-proposal-comment-position').text(button.dataset.itemName);
                            $comment.val(button.dataset.commentDraft || '');
                            $container.closest('.modal').find('.modal-close').attr('aria-label', 'Закрыть');

                            function updateComment() {
                                const value = $comment.val();
                                $counter.text(value.length + '/' + $comment[0].maxLength);
                                $add.prop('disabled', !value.trim());
                            }

                            $comment.on('input', updateComment);
                            $form.on('submit', function (event) {
                                event.preventDefault();
                                const comment = $comment.val().trim();
                                if (!comment || comment.length > $comment[0].maxLength) return;
                                button.dataset.commentDraft = comment;
                                button.querySelector('span').textContent = 'Черновик';
                                button.title = 'Комментарий пока хранится только в этой форме';
                                dialog.close();
                            });
                            updateComment();
                            $comment.trigger('focus');
                        }
                    });
                })
                .on('click.participation', '.js-participation-expand', async function () {
                    const table = this.closest('.tender-participation-proposal__table-wrap');
                    try {
                        if (document.fullscreenElement === table) {
                            await document.exitFullscreen();
                        } else {
                            await table.requestFullscreen();
                        }
                    } catch {
                        $.AlertManager.showError('Не удалось переключить полноэкранный режим');
                    }
                })
                .on('change.participation', '.js-participation-criterion-file, .js-participation-doc-file', async function () {
                    const file = this.files[0];
                    if (!file || saving) return;

                    const $input = $(this);
                    const $criterion = $input.closest('[data-criterion-id]');
                    const $row = $criterion.length ? $criterion : $input.closest('.js-participation-doc-row');
                    const data = new FormData();
                    data.append('file', file);
                    pendingUploads++;
                    $input.addClass('loading').prop('disabled', true);
                    updateActions();

                    try {
                        const reply = await request('/file/upload/', data, 'Не удалось загрузить файл');
                        if (!reply) return;

                        $row.attr('data-file-link-id', reply.file_link_id);
                        if ($criterion.length) {
                            $row.find('.js-participation-criterion-file-name').text(reply.filename);
                            $row.find('.js-participation-criterion-file-link').hide();
                        } else {
                            $row.addClass('is-ready').find('.js-participation-doc-status').text(reply.filename);
                            $row.find('.js-participation-doc-meta').text('Файл загружен · ' + Math.ceil(reply.size / 1024) + ' КБ');
                            $row.find('.js-participation-doc-view').attr('href', '#');
                            $row.data('pendingFile', file);
                            $row.find('.proposal-document__pending .badge').attr('data-status', 'success')
                                .find('.badge__text').text('Ожидает сохранения');
                            $row.find('.proposal-document__upload input').attr('aria-label', 'Заменить файл для «' + $row.attr('data-doc-name') + '»');
                            updateDocuments();
                        }
                    } finally {
                        $input.removeClass('loading').val('');
                        pendingUploads--;
                        updateActions();
                    }
                })
                .on('click.participation', '.js-participation-doc-view', function (event) {
                    const file = $(this).closest('.js-participation-doc-row').data('pendingFile');
                    if (!file) return;
                    event.preventDefault();
                    const url = URL.createObjectURL(file);
                    const link = document.createElement('a');
                    link.href = url;
                    if (file.type === 'application/pdf') {
                        link.target = '_blank';
                        link.rel = 'noopener';
                    } else {
                        link.download = file.name;
                    }
                    link.click();
                    window.setTimeout(function () { URL.revokeObjectURL(url); }, 60000);
                })
                .on('click.participation', '.js-participation-doc-remove', function () {
                    const $row = $(this).closest('.js-participation-doc-row');
                    const $input = $row.find('.js-participation-doc-file');
                    if (saving || $input.hasClass('loading')) return;
                    $row.removeClass('is-ready').attr('data-file-link-id', '0').removeData('pendingFile');
                    $row.find('.js-participation-doc-view').removeAttr('href');
                    $row.find('.js-participation-doc-status').text('Файл не загружен');
                    $row.find('.js-participation-doc-meta').text('PDF, DOC, DOCX до 10 МБ');
                    $row.find('.proposal-document__pending .badge').attr('data-status', 'warning')
                        .find('.badge__text').text('Ожидает документ');
                    $input.attr('aria-label', 'Загрузить файл для «' + $row.attr('data-doc-name') + '»').trigger('focus');
                    updateDocuments();
                })
                .on('click.participation', '.js-participation-proposal-sub, .js-participation-go-documents', function () {
                    const sub = this.dataset.sub;
                    const $tabs = $root.find('.js-participation-proposal-sub');
                    const $selected = $tabs.filter('[data-sub="' + sub + '"]');
                    $tabs.removeClass('is-active').attr('aria-pressed', 'false');
                    $selected.addClass('is-active').attr('aria-pressed', 'true');
                    $root.find('.tender-participation-proposal__panel').prop('hidden', true)
                        .filter('[data-sub="' + sub + '"]').prop('hidden', false);
                    $root.find('[data-proposal-action]').prop('hidden', true)
                        .filter('[data-proposal-action="' + sub + '"]').prop('hidden', false);
                    if (this.classList.contains('js-participation-go-documents')) $selected.trigger('focus');
                })
                .on('click.participation', '.js-participation-save-next, .js-participation-submit', async function () {
                    if (saving || pendingUploads) return;
                    saving = true;
                    updateActions();

                    try {
                        if (this.classList.contains('js-participation-save-next')) {
                            const criteria = $root.find('[data-criterion-id]').map(function () {
                                const $row = $(this);
                                return {
                                    criterion_id: Number(this.dataset.criterionId),
                                    value: $row.find('.js-participation-criterion-value').val() || '',
                                    confirmed: Number($row.find('.js-participation-criterion-confirmed').is(':checked')),
                                    file_link_id: Number(this.dataset.fileLinkId) || null
                                };
                            }).get();
                            const saved = await request('/save/', { data: { step: 'nonPrice', criteria: criteria.length ? criteria : '' } }, 'Не удалось сохранить ответы');
                            if (saved) window.location.href = window.location.pathname;
                            return;
                        }

                        const items = $root.find('.js-participation-price').map(function () {
                            return {
                                tender_item_id: Number(this.dataset.tenderItemId),
                                price_per_unit: this.value,
                                vat_rate: this.closest('.js-participation-lot-row').querySelector('.js-participation-vat').value
                            };
                        }).get();
                        const documents = $root.find('.js-participation-doc-row').map(function () {
                            const file = Number(this.dataset.fileLinkId);
                            const id = Number(this.dataset.appDocId);
                            if (!file && !this.dataset.comment) return null;
                            return {
                                id: id,
                                tender_document_id: Number(this.dataset.tenderDocumentId),
                                name: this.dataset.docName,
                                comment: this.dataset.comment || '',
                                file_link_id: file || null
                            };
                        }).get();
                        const saved = await request('/save/', { data: {
                            step: 'proposal',
                            items: items.length ? items : '',
                            documents: documents.length ? documents : ''
                        } }, 'Не удалось сохранить предложение');
                        if (!saved) return;

                        const savedDocuments = new Map((saved.application?.documents || []).map(function (document) {
                            return [document.tender_document_id, document.id];
                        }));
                        $root.find('.js-participation-doc-row').each(function () {
                            this.dataset.appDocId = savedDocuments.get(Number(this.dataset.tenderDocumentId)) || 0;
                        });

                        if (this.dataset.submit === '1') {
                            const submitted = await request('/submit/', {}, 'Не удалось подать заявку');
                            if (!submitted) return;
                        }
                        window.location.href = applicationUrl;
                    } finally {
                        saving = false;
                        updateActions();
                    }
                });

            updateLots();
            updateDocuments();
            $root.find('.js-participation-criterion-date').each(function () {
                if (this._flatpickr) return;
                const label = this.getAttribute('aria-labelledby');
                $.Cabinet.utils.initDatePicker($(this), {
                    dateFormat: 'Y-m-d',
                    altInput: true,
                    altFormat: 'd.m.Y',
                    allowInput: false,
                    onReady: function (dates, dateString, picker) {
                        if (label && picker.altInput) picker.altInput.setAttribute('aria-labelledby', label);
                    }
                });
            });
        }
    });

})(jQuery);
