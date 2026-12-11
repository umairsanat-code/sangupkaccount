/*
 * Cheapest Flight Finder (/flight-finder)
 *  - search form: compact flight-search bar, multi-date pickers in popovers, passengers dropdown, airport
 *    autocomplete (static list), nearby airports, multi-city flights, "More options", live size of the search and
 *    the SerpApi searches it uses (same rules as the server: FlightSearchRequest / CheapestFlightService::estimate)
 *  - results page: starts the search, shows its progress, "Copy for Amadeus", sortable results table
 * Needs jQuery and toastr (public/js/app.js) and DataTables (layouts/master). Settings: window.FF_CONFIG.
 */
(function ($) {
    'use strict';

    var CFG = window.FF_CONFIG || {};
    var LIMITS = CFG.limits || {};
    var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var WEEKDAYS = ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'];

    function esc(value) {
        return String(value === null || value === undefined ? '' : value).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function plural(n, word) {
        return n + ' ' + word + (n === 1 ? '' : 's');
    }

    /** The first date of each run of dates that fits one price-calendar search (PairBuilder::sweeps, no gap limit). */
    function sweeps(dates, maxSpan) {
        var firsts = [], first = null;
        $.each(dates, function (i, d) {
            if (first === null || D.diff(first, d) + 1 > maxSpan) {
                firsts.push(d);
                first = d;
            }
        });

        return firsts;
    }

    /* ---------- dates as Y-m-d strings (noon, so summer-time changes never shift a day) ---------- */
    var D = {
        pad: function (n) { return (n < 10 ? '0' : '') + n; },
        ymd: function (d) { return d.getFullYear() + '-' + D.pad(d.getMonth() + 1) + '-' + D.pad(d.getDate()); },
        parse: function (s) { var p = String(s).split('-'); return new Date(+p[0], +p[1] - 1, +p[2], 12); },
        valid: function (s) { return /^\d{4}-\d{2}-\d{2}$/.test(s) && D.ymd(D.parse(s)) === s; },
        add: function (s, days) { var d = D.parse(s); d.setDate(d.getDate() + days); return D.ymd(d); },
        diff: function (a, b) { return Math.round((D.parse(b) - D.parse(a)) / 86400000); },
        dayMonth: function (s) { var d = D.parse(s); return d.getDate() + ' ' + MON[d.getMonth()]; },
        weekday: function (s) { return WEEKDAYS[(D.parse(s).getDay() + 6) % 7]; },
        firstOfMonth: function (s) { return s.slice(0, 8) + '01'; },
        addMonths: function (firstOfMonth, n) { var d = D.parse(firstOfMonth); d.setDate(1); d.setMonth(d.getMonth() + n); return D.ymd(d); }
    };

    /* =====================================================================================================
     * Multi-date picker: click days (Shift+click = every day between two clicks) or add a from–to range.
     * Keeps one hidden input per date (name e.g. "outbound_dates[]").
     * ===================================================================================================== */
    function DatePicker($el, opts) {
        var self = this;
        this.$el = $el;
        this.name = opts.name;
        this.max = opts.max || 31;
        this.min = opts.min && opts.min > CFG.today ? opts.min : CFG.today;
        this.onChange = opts.onChange || $.noop;
        this.$summary = opts.summary || null;   // the field that shows the chosen dates (popover pickers)
        this.selected = {};
        this.last = null;
        $.each(opts.dates || [], function (i, d) {
            if (D.valid(d)) {
                self.selected[d] = true;
            }
        });
        this.view = D.firstOfMonth(this.sorted()[0] || this.min);
        if (this.view < D.firstOfMonth(this.min)) {
            this.view = D.firstOfMonth(this.min);
        }
        this.build();
        this.render();
    }

    DatePicker.prototype.sorted = function () {
        return Object.keys(this.selected).sort();
    };

    DatePicker.prototype.count = function () {
        return Object.keys(this.selected).length;
    };

    DatePicker.prototype.build = function () {
        var self = this;
        this.$el.addClass('ff-picker').html(
            '<div class="ff-cal">' +
                '<div class="ff-cal-nav">' +
                    '<button type="button" class="btn btn-light ff-prev" title="Previous month" aria-label="Previous month">&lsaquo;</button>' +
                    '<button type="button" class="btn btn-light ff-next" title="Next month" aria-label="Next month">&rsaquo;</button>' +
                '</div>' +
                '<div class="ff-months"></div>' +
            '</div>' +
            '<div class="ff-side">' +
                '<div class="d-flex flex-wrap align-items-center" style="gap:6px;">' +
                    '<input type="date" class="form-control form-control-sm ff-from" aria-label="Range from">' +
                    '<span class="ff-muted">to</span>' +
                    '<input type="date" class="form-control form-control-sm ff-to" aria-label="Range to">' +
                    '<button type="button" class="btn btn-sm btn-outline-primary ff-add-range"><i class="fa fa-plus"></i> Add range</button>' +
                '</div>' +
                '<div class="ff-range-msg ff-muted"></div>' +
                '<div class="d-flex justify-content-between align-items-center">' +
                    '<span class="ff-count"></span>' +
                    '<button type="button" class="btn btn-link btn-sm p-0 ff-clear">Clear all</button>' +
                '</div>' +
                '<div class="ff-chips"></div>' +
                '<div class="ff-inputs"></div>' +
            '</div>'
        );
        this.$el.on('click', '.ff-prev', function () { self.shift(-1); });
        this.$el.on('click', '.ff-next', function () { self.shift(1); });
        this.$el.on('click', '.ff-day', function (e) { self.clickDay($(this).attr('data-date'), e.shiftKey); });
        this.$el.on('click', '.ff-add-range', function () { self.addRange(); });
        this.$el.on('click', '.ff-clear', function () {
            self.selected = {};
            self.last = null;
            self.changed();
        });
        this.$el.on('click', '.ff-chip button', function () {
            self.removeRun($(this).attr('data-from'), $(this).attr('data-to'));
        });
        this.$el.on('change', '.ff-from', function () {
            var $to = self.$el.find('.ff-to');
            if (this.value && (!$to.val() || $to.val() < this.value)) {
                $to.val(this.value);
            }
        });
        this.$el.on('keydown', '.ff-from, .ff-to', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                self.addRange();
            }
        });
    };

    DatePicker.prototype.monthsShown = function () {
        return window.innerWidth < 640 ? 1 : 2;   // the pickers open in popovers: the window decides
    };

    /** "Fr 6 Mar", "6–10 Mar · 5 dates" or "28 Feb – 6 Mar · 4 dates" for the field. */
    DatePicker.prototype.summary = function () {
        var dates = this.sorted(), n = dates.length;
        if (!n) {
            return '<span class="ff-placeholder">Add dates</span>';
        }
        var first = dates[0], last = dates[n - 1], text;
        if (n === 1) {
            text = D.weekday(first) + ' ' + D.dayMonth(first);
        } else if (first.slice(0, 7) === last.slice(0, 7)) {
            text = D.parse(first).getDate() + '–' + D.dayMonth(last);
        } else {
            text = D.dayMonth(first) + ' – ' + D.dayMonth(last);
        }

        return esc(text) + (n > 1 ? ' <span class="ff-date-n">' + n + ' dates</span>' : '');
    };

    DatePicker.prototype.shift = function (months) {
        var next = D.addMonths(this.view, months);
        if (next < D.firstOfMonth(this.min)) {
            next = D.firstOfMonth(this.min);
        }
        this.view = next;
        this.render();
    };

    DatePicker.prototype.message = function (text) {
        var $msg = this.$el.find('.ff-range-msg').text(text || '');
        clearTimeout(this.msgTimer);
        if (text) {
            this.msgTimer = setTimeout(function () { $msg.text(''); }, 6000);
        }
    };

    DatePicker.prototype.clickDay = function (date, shift) {
        if (!D.valid(date) || date < this.min) {
            return;
        }
        if (shift && this.last && this.last !== date) {
            var from = this.last < date ? this.last : date;
            var to = this.last < date ? date : this.last;
            this.addDates(from, to);
        } else if (this.selected[date]) {
            delete this.selected[date];
        } else if (this.count() >= this.max) {
            this.message('Up to ' + this.max + ' dates: remove one first.');
            return;
        } else {
            this.selected[date] = true;
        }
        this.last = date;
        this.changed();
    };

    /** Add every day from..to (inclusive) while there is room. */
    DatePicker.prototype.addDates = function (from, to) {
        var added = 0, skipped = 0;
        if (from < this.min) {
            from = this.min;
        }
        for (var d = from; d <= to; d = D.add(d, 1)) {
            if (this.selected[d]) {
                continue;
            }
            if (this.count() >= this.max) {
                skipped++;
                continue;
            }
            this.selected[d] = true;
            added++;
        }
        if (skipped) {
            this.message('Up to ' + this.max + ' dates: ' + plural(skipped, 'day') + ' of the range not added.');
        }

        return added;
    };

    DatePicker.prototype.addRange = function () {
        var from = this.$el.find('.ff-from').val();
        var to = this.$el.find('.ff-to').val() || from;
        if (!D.valid(from) || !D.valid(to)) {
            this.message('Pick the first and the last day of the range.');
            return;
        }
        if (to < from) {
            var swap = from;
            from = to;
            to = swap;
        }
        if (to < this.min) {
            this.message('That range is in the past.');
            return;
        }
        this.addDates(from, to);
        this.$el.find('.ff-from, .ff-to').val('');
        this.view = D.firstOfMonth(from < this.min ? this.min : from);
        this.changed();
    };

    DatePicker.prototype.removeRun = function (from, to) {
        for (var d = from; d <= to; d = D.add(d, 1)) {
            delete this.selected[d];
        }
        this.changed();
    };

    /** Consecutive selected days grouped: [{from, to, n}] */
    DatePicker.prototype.runs = function () {
        var runs = [];
        $.each(this.sorted(), function (i, d) {
            var last = runs[runs.length - 1];
            if (last && D.diff(last.to, d) === 1) {
                last.to = d;
                last.n++;
            } else {
                runs.push({ from: d, to: d, n: 1 });
            }
        });

        return runs;
    };

    DatePicker.prototype.setMin = function (min) {
        min = min && min > CFG.today ? min : CFG.today;
        if (min === this.min) {
            return;
        }
        this.min = min;
        if (this.view < D.firstOfMonth(min) && !this.count()) {
            this.view = D.firstOfMonth(min);
        }
        this.render();
    };

    DatePicker.prototype.setName = function (name) {
        this.name = name;
        this.renderInputs();
    };

    DatePicker.prototype.changed = function () {
        this.render();
        this.onChange(this.sorted());
    };

    DatePicker.prototype.render = function () {
        var html = '';
        var months = this.monthsShown();
        for (var m = 0; m < months; m++) {
            var first = D.parse(D.addMonths(this.view, m));
            var year = first.getFullYear(), month = first.getMonth();
            var days = new Date(year, month + 1, 0).getDate();
            var lead = (first.getDay() + 6) % 7;
            html += '<div class="ff-month"><div class="ff-month-title">' + MONTHS[month] + ' ' + year + '</div><div class="ff-grid">';
            for (var w = 0; w < 7; w++) {
                html += '<span class="wd">' + WEEKDAYS[w] + '</span>';
            }
            for (var i = 0; i < lead; i++) {
                html += '<span></span>';
            }
            for (var day = 1; day <= days; day++) {
                var date = year + '-' + D.pad(month + 1) + '-' + D.pad(day);
                var cls = 'ff-day' + (this.selected[date] ? ' sel' : '') + (date === CFG.today ? ' today' : '');
                html += '<button type="button" class="' + cls + '" data-date="' + date + '"' + (date < this.min ? ' disabled' : '') +
                    ' aria-pressed="' + (this.selected[date] ? 'true' : 'false') + '">' + day + '</button>';
            }
            html += '</div></div>';
        }
        this.$el.find('.ff-months').html(html);
        this.$el.find('.ff-prev').prop('disabled', this.view <= D.firstOfMonth(this.min));
        this.$el.find('.ff-from, .ff-to').attr('min', this.min);

        var n = this.count();
        this.$el.find('.ff-count').text(n + ' / ' + this.max + ' dates' + (n >= this.max ? ' (full)' : '')).toggleClass('full', n >= this.max);
        this.$el.find('.ff-clear').toggle(n > 0);
        this.$el.find('.ff-chips').html($.map(this.runs(), function (run) {
            var text;
            if (run.n === 1) {
                text = D.weekday(run.from) + ' ' + D.dayMonth(run.from);
            } else if (run.from.slice(0, 7) === run.to.slice(0, 7)) {
                text = D.parse(run.from).getDate() + '–' + D.dayMonth(run.to) + ' (' + run.n + ')';
            } else {
                text = D.dayMonth(run.from) + ' – ' + D.dayMonth(run.to) + ' (' + run.n + ')';
            }

            return '<span class="ff-chip">' + esc(text) + '<button type="button" data-from="' + run.from + '" data-to="' + run.to +
                '" title="Remove" aria-label="Remove ' + esc(text) + '">&times;</button></span>';
        }).join('') || '<span class="ff-muted">No dates yet: click days in the calendar.</span>');
        this.renderInputs();
        if (this.$summary) {
            this.$summary.html(this.summary());
        }
    };

    DatePicker.prototype.renderInputs = function () {
        var name = this.name;
        this.$el.find('.ff-inputs').html($.map(this.sorted(), function (d) {
            return '<input type="hidden" name="' + esc(name) + '" value="' + d + '">';
        }).join(''));
    };

    /* =====================================================================================================
     * Airports: static list (resources/data/airports.json) + groups of nearby airports.
     * ===================================================================================================== */
    var Airports = {
        ready: null,
        loaded: false,
        byCode: {},
        list: [],
        groups: {},

        load: function () {
            var self = this;
            if (!this.ready) {
                this.ready = $.getJSON(CFG.airportsUrl).then(function (data) {
                    $.each(data.airports || [], function (i, a) {
                        var item = { code: a[0], name: a[1], city: a[2], country: a[3], order: i };   // the list is sorted by importance
                        item.cityKey = self.key(a[2]);
                        item.nameKey = self.key(a[1]);
                        item.all = self.key(a[0] + ' ' + a[1] + ' ' + a[2] + ' ' + a[3]);
                        self.byCode[a[0]] = item;
                        self.list.push(item);
                    });
                    $.each(data.groups || [], function (i, group) {
                        $.each(group, function (j, code) {
                            self.groups[code] = group;
                        });
                    });
                    self.loaded = true;

                    return self;
                }, function () {
                    return self; // no list: agents can still type 3-letter codes
                });
            }

            return this.ready;
        },

        key: function (text) {
            text = String(text || '').toLowerCase();

            return text.normalize ? text.normalize('NFD').replace(/[̀-ͯ]/g, '') : text;
        },

        find: function (query) {
            var q = this.key($.trim(query));
            if (!q) {
                return [];
            }
            var found = [];
            $.each(this.list, function (i, a) {
                var code = a.code.toLowerCase(), rank = null;
                if (code === q) {
                    rank = 0;
                } else if (a.cityKey.indexOf(q) === 0) {
                    rank = 1;
                } else if (code.indexOf(q) === 0) {
                    rank = 2;
                } else if (a.nameKey.indexOf(q) === 0 || (' ' + a.cityKey).indexOf(' ' + q) >= 0 || (' ' + a.nameKey).indexOf(' ' + q) >= 0) {
                    rank = 3;
                } else if (q.length > 2 && a.all.indexOf(q) >= 0) {
                    rank = 4;
                }
                if (rank !== null) {
                    found.push({ rank: rank, airport: a });
                }
            });
            found.sort(function (x, y) {
                return x.rank - y.rank || x.airport.order - y.airport.order;   // Heathrow before London City
            });

            return $.map(found.slice(0, 12), function (f) { return f.airport; });
        },

        /** Other airports of the same area (London, Paris, Lahore…). */
        near: function (code) {
            return $.grep(this.groups[code] || [], function (c) { return c !== code; });
        },

        describe: function (code) {
            var a = this.byCode[code];

            return a ? a.name + ' · ' + a.city + ', ' + a.country : '';
        }
    };

    /* ---------- autocomplete on every .ff-code input ---------- */
    var AC = {
        list: function ($input) {
            var $wrap = $input.closest('.ff-ac');
            var $list = $wrap.children('.ff-ac-list');
            if (!$list.length) {
                $list = $('<div class="ff-ac-list" role="listbox"></div>').appendTo($wrap);
            }

            return $list;
        },

        open: function ($input) {
            var items = Airports.find($input.val());
            var $list = this.list($input);
            if (!items.length || !$input.is(':focus')) {
                this.close($input);
                return;
            }
            $list.html($.map(items, function (a, i) {
                return '<div class="ff-ac-item' + (i === 0 ? ' active' : '') + '" role="option" data-code="' + esc(a.code) + '">' +
                    '<span class="c">' + esc(a.code) + '</span><span class="n">' + esc(a.city) + ' · ' + esc(a.name) + '</span>' +
                    '<span class="k">' + esc(a.country) + '</span></div>';
            }).join('')).removeClass('to-left').addClass('open');
            if ($list[0].getBoundingClientRect().right > window.innerWidth - 8) {
                $list.addClass('to-left');   // a field near the right edge: open the list leftwards
            }
        },

        close: function ($input) {
            $input.closest('.ff-ac').children('.ff-ac-list').removeClass('open').empty();
        },

        isOpen: function ($input) {
            return $input.closest('.ff-ac').children('.ff-ac-list').hasClass('open');
        },

        move: function ($input, step) {
            var $items = this.list($input).find('.ff-ac-item');
            if (!$items.length) {
                return;
            }
            var index = $items.index($items.filter('.active')) + step;
            index = Math.max(0, Math.min($items.length - 1, index));
            $items.removeClass('active').eq(index).addClass('active')[0].scrollIntoView({ block: 'nearest' });
        },

        pick: function ($input, code) {
            this.close($input);
            if ($input.hasClass('ff-tag-input')) {
                Extras.add($input.closest('.ff-extra'), code);
                $input.val('');
            } else {
                $input.val(code).trigger('change');
            }
        }
    };

    function bindAutocomplete() {
        $(document).on('focus', '.ff-code', function () {
            Airports.load();
        });
        $(document).on('input', '.ff-code', function () {
            var $input = $(this);
            Airports.load().then(function () { AC.open($input); });
        });
        $(document).on('keydown', '.ff-code', function (e) {
            var $input = $(this);
            var open = AC.isOpen($input);
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                if (open) {
                    e.preventDefault();
                    AC.move($input, e.key === 'ArrowDown' ? 1 : -1);
                }
            } else if (e.key === 'Enter') {
                var $active = AC.list($input).find('.ff-ac-item.active');
                var typed = $.trim($input.val()).toUpperCase();
                if (open && $active.length) {
                    e.preventDefault();
                    AC.pick($input, $active.attr('data-code'));
                } else if ($input.hasClass('ff-tag-input') && /^[A-Z]{3}$/.test(typed)) {
                    e.preventDefault();
                    AC.pick($input, typed);
                } else if ($input.hasClass('ff-tag-input')) {
                    e.preventDefault();
                }
            } else if (e.key === 'Escape' && open) {
                e.preventDefault();
                AC.close($input);
            } else if (e.key === 'Tab' && open) {
                var $first = AC.list($input).find('.ff-ac-item.active');
                if ($first.length && !/^[A-Za-z]{3}$/.test($.trim($input.val()))) {
                    AC.pick($input, $first.attr('data-code'));
                }
            }
        });
        $(document).on('mousedown', '.ff-ac-item', function (e) {
            e.preventDefault(); // keep the focus in the input
            AC.pick($(this).closest('.ff-ac').find('.ff-code'), $(this).attr('data-code'));
        });
        $(document).on('blur', '.ff-code', function () {
            var $input = $(this);
            setTimeout(function () { AC.close($input); }, 120);
            var value = $.trim($input.val());
            if (/^[A-Za-z]{3}$/.test(value) && value !== value.toUpperCase()) {
                $input.val(value.toUpperCase()).trigger('change');
            }
            // a known airport typed into a nearby-airport box is added (unknown codes need Enter)
            if ($input.hasClass('ff-tag-input') && /^[A-Za-z]{3}$/.test(value) && Airports.byCode[value.toUpperCase()]) {
                AC.pick($input, value.toUpperCase());
            }
        });
        $(document).on('change', '.ff-code:not(.ff-tag-input)', function () {
            showAirportName($(this));
        });
    }

    function showAirportName($input) {
        var $label = $input.closest('.ff-field, .form-group').find('.ff-airport-name');
        var code = $.trim($input.val()).toUpperCase();
        if (!code) {
            $label.text('').removeClass('text-danger');
            return;
        }
        Airports.load().then(function () {
            var text = Airports.describe(code);
            if (!text && Airports.loaded) {
                text = /^[A-Z]{3}$/.test(code) ? 'Not in the airport list - check the code' : 'Pick an airport from the list or type its 3-letter code';
            }
            $label.text(text).toggleClass('text-danger', !Airports.describe(code) && Airports.loaded);
        });
    }

    /* =====================================================================================================
     * Nearby airports (round trip / one way): chips with hidden inputs, max per side, suggestions per area.
     * ===================================================================================================== */
    var Extras = {
        codes: function ($extra) {
            return $extra.find('input[type=hidden]').map(function () { return this.value; }).get();
        },

        main: function ($extra) {
            return $.trim($($extra.attr('data-for')).val()).toUpperCase();
        },

        add: function ($extra, code) {
            code = String(code || '').toUpperCase();
            if (!/^[A-Z]{3}$/.test(code) || code === this.main($extra) || this.codes($extra).indexOf(code) >= 0) {
                return;
            }
            if (this.codes($extra).length >= (LIMITS.max_nearby || 2)) {
                toastr.warning('Up to ' + (LIMITS.max_nearby || 2) + ' nearby airports per side.');
                return;
            }
            var title = Airports.describe(code);
            $('<span class="ff-chip"></span>')
                .attr('title', title)
                .text(code)
                .append($('<input type="hidden">').attr('name', $extra.attr('data-name')).val(code))
                .append('<button type="button" aria-label="Remove">&times;</button>')
                .insertBefore($extra.find('.ff-tags .ff-ac'));
            this.refresh($extra);
        },

        refresh: function ($extra) {
            var self = this;
            var codes = this.codes($extra);
            $extra.find('.ff-tags').toggleClass('full', codes.length >= (LIMITS.max_nearby || 2));
            Airports.load().then(function () {
                var main = self.main($extra);
                var near = $.grep(Airports.near(main), function (c) { return codes.indexOf(c) < 0; });
                var $suggest = $extra.find('.ff-suggest').empty();
                if (near.length && codes.length < (LIMITS.max_nearby || 2)) {
                    $suggest.append('Near ' + esc(main) + ': ');
                    $.each(near, function (i, c) {
                        $('<button type="button"></button>').text('+ ' + c).attr('title', Airports.describe(c)).attr('data-code', c).appendTo($suggest);
                    });
                }
            });
            Form.update();
        }
    };

    /* =====================================================================================================
     * Popovers of the search bar (dates, passengers): one open at a time; outside click, Esc or Done closes.
     * ===================================================================================================== */
    var Pop = {
        toggle: function ($trigger) {
            var $pop = $($trigger.attr('data-pop'));
            var wasOpen = $pop.hasClass('open');
            this.closeAll();
            if (wasOpen || !$pop.length) {
                return;
            }
            $pop.removeClass('to-left').addClass('open');
            $trigger.attr('aria-expanded', 'true').addClass('active');
            var picker = $pop.data('picker');
            if (picker) {
                picker.render();   // months shown depend on the space
            }
            if ($pop[0].getBoundingClientRect().right > window.innerWidth - 8) {
                $pop.addClass('to-left');   // near the right edge: open leftwards
            }
        },

        closeAll: function () {
            $('.ff-pop.open').removeClass('open');
            $('[data-pop]').attr('aria-expanded', 'false').removeClass('active');
        },

        bind: function () {
            var self = this;
            $(document).on('click', '[data-pop]', function (e) {
                e.preventDefault();
                self.toggle($(this));
            });
            $(document).on('click', '.ff-pop-done', function () { self.closeAll(); });
            $(document).on('mousedown touchstart', function (e) {
                if (!$(e.target).closest('.ff-pop, [data-pop]').length) {
                    self.closeAll();
                }
            });
            $(document).on('keydown', function (e) {
                if (e.key === 'Escape' && $('.ff-pop.open').length) {
                    self.closeAll();
                }
            });
        }
    };

    /* ---------- SerpApi searches left on the keys (free check, kept 10 minutes by the server) ---------- */
    var Quota = {
        data: null,

        load: function () {
            if (!CFG.quotaUrl) {
                return;
            }
            $.getJSON(CFG.quotaUrl).done(function (q) {
                Quota.data = q;
                Form.update();
            });
        },

        /** Searches the keys can make now (this month, within the hourly limit), or null when unknown. */
        left: function () {
            var known = false, sum = 0;
            $.each((this.data && this.data.keys) || [], function (i, key) {
                if (key.ok) {
                    known = true;
                    var left = key.searches_left;
                    if (key.hour_left !== null && key.hour_left !== undefined) {
                        left = Math.min(left, key.hour_left);
                    }
                    sum += Math.max(0, left);
                }
            });

            return known ? sum : null;
        },

        /** "main 236 · backup 250 left this month", or why a key can't search. */
        title: function () {
            return $.map((this.data && this.data.keys) || [], function (key) {
                return key.label + ': ' + (key.ok ? key.searches_left + (key.per_month ? ' of ' + key.per_month : '') + ' left this month' +
                    (key.hour_left !== null && key.hour_left !== undefined ? ', ' + key.hour_left + ' this hour' : '') : (key.invalid ? 'refused by SerpApi' : 'could not be checked'));
            }).join('\n');
        }
    };

    /* =====================================================================================================
     * Search form
     * ===================================================================================================== */
    var Form = {
        pickers: {},
        legs: [],
        legSeq: 0,
        ready: false,

        init: function () {
            var form = CFG.form || {};
            var self = this;

            Pop.bind();
            this.pickers.out = new DatePicker($('#ffOutbound'), {
                name: 'outbound_dates[]', max: LIMITS.max_dates, dates: form.outbound_dates, summary: $('#ffOutText'),
                onChange: function (dates) {
                    self.pickers.ret.setMin(dates[0]);   // grey out return days before the first outbound date
                    self.update();
                }
            });
            this.pickers.ret = new DatePicker($('#ffReturn'), {
                name: 'return_dates[]', max: LIMITS.max_dates, dates: form.return_dates, min: this.pickers.out.sorted()[0], summary: $('#ffRetText'),
                onChange: function () { self.update(); }
            });
            $('#ffOutPop').data('picker', this.pickers.out);
            $('#ffRetPop').data('picker', this.pickers.ret);

            // passengers: - / + buttons
            $(document).on('click', '.ff-stepper button', function () {
                var $input = $(this).siblings('input');
                var min = parseInt($input.attr('min'), 10) || 0, max = parseInt($input.attr('max'), 10) || 9;
                var value = (parseInt($input.val(), 10) || 0) + parseInt($(this).attr('data-step'), 10);
                $input.val(Math.max(min, Math.min(max, value))).trigger('input');
            });

            // more options
            $('#ffMoreBtn').on('click', function () {
                var open = !$('#ffForm').hasClass('ff-more-open');
                $('#ffForm').toggleClass('ff-more-open', open);
                $(this).attr('aria-expanded', open ? 'true' : 'false');
            });

            // nearby airports
            $('.ff-extra').each(function () {
                var $extra = $(this);
                var values = form[$extra.attr('data-name').replace('[]', '')] || [];
                $.each(values, function (i, code) { Extras.add($extra, code); });
                Extras.refresh($extra);
            });
            $(document).on('click', '.ff-extra .ff-chip button', function () {
                var $extra = $(this).closest('.ff-extra');
                $(this).closest('.ff-chip').remove();
                Extras.refresh($extra);
            });
            $(document).on('click', '.ff-suggest button', function () {
                Extras.add($(this).closest('.ff-extra'), $(this).attr('data-code'));
            });
            $('#ffOrigin, #ffDestination').on('change', function () {
                $('.ff-extra').each(function () { Extras.refresh($(this)); });
            });
            $('#ffNearby').on('change', function () { self.applyTrip(); });
            $('#ffSwap').on('click', function () {
                var origin = $('#ffOrigin').val();
                $('#ffOrigin').val($('#ffDestination').val()).trigger('change');
                $('#ffDestination').val(origin).trigger('change');
                var $o = $('#ffOriginExtra'), $d = $('#ffDestinationExtra');
                var oCodes = Extras.codes($o), dCodes = Extras.codes($d);
                $o.add($d).find('.ff-chip').remove();
                $.each(dCodes, function (i, c) { Extras.add($o, c); });
                $.each(oCodes, function (i, c) { Extras.add($d, c); });
                Extras.refresh($o);
                Extras.refresh($d);
            });

            // multi-city legs
            $.each(form.legs && form.legs.length ? form.legs : [{}, {}], function (i, leg) { self.addLeg(leg); });
            while (this.legs.length < (LIMITS.min_legs || 2)) {
                this.addLeg({});
            }
            $('#ffAddLeg').on('click', function () {
                var previous = self.legs[self.legs.length - 1];
                self.addLeg({ origin: previous ? previous.$el.find('[data-field=destination]').val() : '' });
            });
            $(document).on('click', '.ff-leg-remove', function () {
                self.removeLeg($(this).closest('.ff-leg'));
            });

            // trip type
            $('input[name=trip_type]').on('change', function () {
                $('.ff-trip label').removeClass('active');
                $(this).closest('label').addClass('active');
                self.applyTrip();
            });

            $('#ffForm').on('input change', 'input[type=number], select, #ffInclude, #ffExclude, input[name="alliances[]"], #ffOrigin, #ffDestination, [data-field]', function () {
                self.update();
            });
            $('#ffInclude, #ffExclude').on('blur', function () {
                var codes = $.grep(String(this.value).toUpperCase().split(/[\s,;]+/), function (c) { return c !== ''; });
                this.value = codes.filter(function (c, i) { return codes.indexOf(c) === i; }).join(', ');
            });
            $('#ffForm').on('submit', function (e) { self.submit(e); });
            $(window).on('pageshow', function () { self.resetSubmit(); });

            var resizeTimer;
            $(window).on('resize', function () {
                clearTimeout(resizeTimer);
                resizeTimer = setTimeout(function () {
                    self.eachPicker(function (picker) { picker.render(); });
                }, 150);
            });

            $('#ffOrigin, #ffDestination').each(function () { showAirportName($(this)); });
            this.ready = true;
            this.applyTrip();
            Quota.load();
        },

        eachPicker: function (fn) {
            fn(this.pickers.out);
            fn(this.pickers.ret);
            $.each(this.legs, function (i, leg) { fn(leg.picker); });
        },

        tripType: function () {
            return $('input[name=trip_type]:checked').val() || 'round_trip';
        },

        /** Show the fields of the trip type; hidden fields are disabled so they are not sent. */
        applyTrip: function () {
            var trip = this.tripType();
            var toggle = function ($els, show) {
                $els.toggle(show).find('input, select, textarea').prop('disabled', !show); // buttons send nothing
            };
            toggle($('.ff-simple'), trip !== 'multi_city');
            toggle($('.ff-multi'), trip === 'multi_city');
            toggle($('.ff-rt-only'), trip === 'round_trip');
            toggle($('.ff-nearby'), trip !== 'multi_city' && $('#ffNearby').is(':checked'));
            Pop.closeAll();
            this.update();
        },

        /* ---------- multi-city legs ---------- */
        addLeg: function (leg) {
            if (this.legs.length >= (LIMITS.max_legs || 4)) {
                return;
            }
            var self = this;
            var popId = 'ffLegPop' + (++this.legSeq);
            var $el = $(this.legHtml(popId)).appendTo('#ffLegs');
            $el.find('[data-field=origin]').val(leg.origin || '');
            $el.find('[data-field=destination]').val(leg.destination || '');
            $el.find('[data-field=time_from]').val(leg.time_from === null || leg.time_from === undefined ? '' : leg.time_from);
            $el.find('[data-field=time_to]').val(leg.time_to === null || leg.time_to === undefined ? '' : leg.time_to);
            $el.find('[data-field=max_hours]').val(leg.max_hours || '');
            var item = { $el: $el };
            item.picker = new DatePicker($el.find('.ff-leg-dates'), {
                name: 'legs[x][dates][]', max: LIMITS.max_leg_dates, dates: leg.dates, summary: $el.find('.ff-date-text'),
                onChange: function () { self.legsChanged(); }
            });
            $el.find('.ff-pop').data('picker', item.picker);
            this.legs.push(item);
            $el.find('.ff-code').each(function () { showAirportName($(this)); });
            this.legsChanged();
            if (this.ready) {
                this.applyTrip();
            }
        },

        removeLeg: function ($el) {
            if (this.legs.length <= (LIMITS.min_legs || 2)) {
                return;
            }
            this.legs = $.grep(this.legs, function (leg) { return leg.$el[0] !== $el[0]; });
            $el.remove();
            this.legsChanged();
        },

        /** Numbers, input names, and each leg's first selectable date (not before the previous leg). */
        legsChanged: function () {
            var count = this.legs.length;
            $.each(this.legs, function (i, leg) {
                leg.$el.find('.ff-leg-title').text(i + 1).attr('title', 'Flight ' + (i + 1));
                leg.$el.find('[data-field]').each(function () {
                    this.name = 'legs[' + i + '][' + $(this).attr('data-field') + ']';
                });
                leg.picker.setName('legs[' + i + '][dates][]');
                leg.$el.find('.ff-leg-remove').toggle(count > (LIMITS.min_legs || 2));
            });
            for (var i = 1; i < count; i++) {
                this.legs[i].picker.setMin(this.legs[i - 1].picker.sorted()[0] || CFG.today);
            }
            $('#ffAddLeg').prop('disabled', count >= (LIMITS.max_legs || 4));
            this.update();
        },

        /** One multi-city flight: From · To · Dates (popover) · remove; its times show with "More options". */
        legHtml: function (popId) {
            var hours = function (field, last, label) {
                var html = '<select class="custom-select custom-select-sm" data-field="' + field + '" aria-label="' + label + '"><option value="">any time</option>';
                for (var h = 0; h < 24; h++) {
                    html += '<option value="' + h + '">' + D.pad(h) + (last ? ':59' : ':00') + '</option>';
                }

                return html + '</select>';
            };
            var airport = function (field, label) {
                return '<div class="ff-field ff-place"><label>' + label + '</label>' +
                    '<div class="ff-ac"><input type="text" class="ff-code" data-field="' + field + '" maxlength="40" autocomplete="off" placeholder="City or airport" aria-label="' + label + '"></div>' +
                    '<span class="ff-airport-name"></span></div>';
            };

            return '<div class="ff-leg">' +
                '<div class="ff-bar">' +
                    '<span class="ff-leg-title"></span>' +
                    airport('origin', 'From') + airport('destination', 'To') +
                    '<div class="ff-field ff-when"><label>Dates</label>' +
                        '<button type="button" class="ff-date-btn" data-pop="#' + popId + '" aria-haspopup="true" aria-expanded="false"><span class="ff-date-text"></span></button>' +
                        '<div class="ff-pop ff-date-pop" id="' + popId + '"><div class="ff-leg-dates"></div>' +
                            '<div class="ff-pop-foot"><span class="ff-muted">Click every day that works · up to ' + (LIMITS.max_leg_dates || 14) + '</span>' +
                            '<button type="button" class="btn btn-sm btn-primary ff-pop-done">Done</button></div>' +
                        '</div>' +
                    '</div>' +
                    '<button type="button" class="ff-leg-remove" title="Remove this flight" aria-label="Remove this flight"><i class="fa fa-times"></i></button>' +
                '</div>' +
                '<div class="ff-leg-opts">' +
                    '<span class="ff-inline">Departs ' + hours('time_from', false, 'Departs from') + ' to ' + hours('time_to', true, 'Departs until') + '</span>' +
                    '<span class="ff-inline">Max travel time <input type="number" class="form-control form-control-sm" data-field="max_hours" min="1" max="99" placeholder="any" aria-label="Max travel time in hours"> h</span>' +
                '</div>' +
            '</div>';
        },

        /* ---------- live size of the search (same rules as the server) ---------- */
        airports: function (mainSelector, extraSelector) {
            var list = [];
            var main = $.trim($(mainSelector).val()).toUpperCase();
            if (main) {
                list.push(main);
            }
            if ($('#ffNearby').is(':checked')) {
                $.each(Extras.codes($(extraSelector)), function (i, code) {
                    if (list.indexOf(code) < 0) {
                        list.push(code);
                    }
                });
            }

            return list;
        },

        combinations: function () {
            var origins = this.airports('#ffOrigin', '#ffOriginExtra');
            var destinations = this.airports('#ffDestination', '#ffDestinationExtra');
            var n = 0;
            $.each(origins, function (i, o) {
                $.each(destinations, function (j, d) {
                    if (o !== d) {
                        n++;
                    }
                });
            });

            return Math.max(1, n);
        },

        number: function (selector) {
            var value = $.trim($(selector).val());

            return value === '' || isNaN(+value) ? null : parseInt(value, 10);
        },

        /** Round trip: every (outbound, return) pair within the stay limits, as PairBuilder::pairs. */
        datePairs: function () {
            var outs = this.pickers.out.sorted(), rets = this.pickers.ret.sorted();
            var min = this.number('#ffMinStay'), max = this.number('#ffMaxStay'), pairs = [];
            $.each(outs, function (i, o) {
                $.each(rets, function (j, r) {
                    var stay = D.diff(o, r);
                    if (stay >= 0 && (min === null || stay >= min) && (max === null || stay <= max)) {
                        pairs.push({ out: o, ret: r, stay: stay });
                    }
                });
            });

            return pairs;
        },

        /**
         * SerpApi searches the search makes at most: CheapestFlightService::estimate() (price calendar, the 3
         * cheapest pairs, the later flights of the cheapest and the best option; small searches check every pair).
         */
        estimate: function (count) {
            var P = CFG.plan || {}, direct = P.directMax || 12, days = P.calendarDays || 60;
            var trip = this.tripType(), calendar = 0, top, later;
            if (!count) {
                return 0;
            }
            if (trip === 'multi_city') {
                $.each(this.legs, function (i, leg) { calendar += sweeps(leg.picker.sorted(), days).length; });
                top = Math.min(P.topMulti || 3, count);
                later = 2 * (this.legs.length - 1);
            } else {
                var routes = this.combinations(), perRoute;
                if (trip === 'one_way') {
                    perRoute = sweeps(this.pickers.out.sorted(), days).length;
                } else {
                    var outs = {}, stays = {}, perStay = 0, maxStay = 0;
                    $.each(this.datePairs(), function (i, pair) {
                        outs[pair.out] = true;
                        (stays[pair.stay] = stays[pair.stay] || []).push(pair.out);
                        maxStay = Math.max(maxStay, pair.stay);
                    });
                    if ((P.tripDays || 0) > 0 && maxStay <= P.tripDays) {
                        $.each(stays, function (stay, dates) { perStay += sweeps(dates, Math.max(1, days - stay)).length; });
                    }
                    perRoute = Object.keys(outs).length;
                    if (perStay && perStay < perRoute) {
                        perRoute = perStay;
                    }
                }
                calendar = perRoute * routes;
                top = Math.min(P.topPairs || 3, count);
                later = trip === 'round_trip' ? 2 : 0;
            }

            return count <= Math.min(calendar + top, direct) ? count + later : calendar + top + later;
        },

        /** Options of "More options" that are not at their default (shown on its button while it is closed). */
        moreCount: function () {
            var defaults = CFG.defaults || {}, trip = this.tripType(), n = 0;
            var set = function (selector) { return $.trim($(selector).val() || '') !== ''; };
            if ($('#ffStops').val() !== defaults.stops) {
                n++;
            }
            if (String(this.number('#ffLayMin')) !== String(defaults.layover_min) || String(this.number('#ffLayMax')) !== String(defaults.layover_max)) {
                n++;
            }
            n += (set('#ffInclude') || $('input[name="alliances[]"]:checked').length ? 1 : 0) + (set('#ffExclude') ? 1 : 0);
            if (trip === 'multi_city') {
                $.each(this.legs, function (i, leg) {
                    leg.$el.find('.ff-leg-opts [data-field]').each(function () { n += $.trim(this.value) !== '' ? 1 : 0; });
                });
            } else {
                n += (set('[name=out_time_from]') || set('[name=out_time_to]') ? 1 : 0) + (set('#ffOutMax') ? 1 : 0);
                if (trip === 'round_trip') {
                    n += (set('#ffMinStay') || set('#ffMaxStay') ? 1 : 0) + (set('[name=ret_time_from]') || set('[name=ret_time_to]') ? 1 : 0) + (set('#ffRetMax') ? 1 : 0);
                }
            }

            return n;
        },

        multiCityCount: function () {
            var minGap = this.number('#ffGapMin') || 0;
            var maxGap = this.number('#ffGapMax');
            maxGap = maxGap === null ? 365 : maxGap;
            var ways = null;
            for (var i = 0; i < this.legs.length; i++) {
                var dates = this.legs[i].picker.sorted();
                if (!dates.length) {
                    return 0;
                }
                var next = {};
                $.each(dates, function (k, date) {
                    if (ways === null) {
                        next[date] = 1;
                        return;
                    }
                    var total = 0;
                    $.each(ways, function (previous, count) {
                        var gap = D.diff(previous, date);
                        if (gap >= 0 && gap >= minGap && gap <= maxGap) {
                            total += count;
                        }
                    });
                    if (total > 0) {
                        next[date] = total;
                    }
                });
                ways = next;
                if ($.isEmptyObject(ways)) {
                    return 0;
                }
            }
            var sum = 0;
            $.each(ways || {}, function (d, count) { sum += count; });

            return sum;
        },

        update: function () {
            if (!this.ready) {
                return;
            }
            var trip = this.tripType();
            var cap = LIMITS.max_searches || 200;
            var state = { searches: 0, over: false, empty: false, message: '' };
            var parts = [], hint = '';

            if (trip === 'multi_city') {
                var missing = $.grep(this.legs, function (leg) { return !leg.picker.count(); }).length;
                state.searches = missing ? 0 : this.multiCityCount();
                if (missing) {
                    state.empty = true;
                    hint = 'Add dates to every flight';
                } else if (!state.searches) {
                    state.empty = true;
                    state.message = 'No date combination keeps the flights in order with the days between flights.';
                } else {
                    parts.push('<b>' + state.searches + '</b> date ' + (state.searches === 1 ? 'combination' : 'combinations'));
                }
            } else {
                var combos = this.combinations(), units = 0, unit;
                if (trip === 'round_trip') {
                    unit = 'date pair';
                    if (!this.pickers.out.count() || !this.pickers.ret.count()) {
                        state.empty = true;
                        hint = 'Add depart and return dates';
                    } else if (!(units = this.datePairs().length)) {
                        state.empty = true;
                        state.message = 'No depart/return pair fits: every return date is before the depart dates or outside the stay limits.';
                    }
                } else {
                    unit = 'date';
                    if (!(units = this.pickers.out.count())) {
                        state.empty = true;
                        hint = 'Add depart dates';
                    }
                }
                if (units) {
                    state.searches = units * combos;
                    parts.push('<b>' + state.searches + '</b> ' + (state.searches === 1 ? unit : unit + 's') + (combos > 1 ? ' <span class="ff-muted">(' + combos + ' routes)</span>' : ''));
                }
            }

            var html;
            if (state.searches > cap) {
                state.over = true;
                state.message = 'Too big: ' + state.searches + ' (limit ' + cap + '). Remove some dates' +
                    (trip === 'multi_city' ? ' or narrow the days between flights.' : (trip === 'round_trip' ? ', set a min/max stay or use fewer nearby airports.' : ' or nearby airports.'));
                html = esc(state.message);
            } else if (state.message) {
                html = esc(state.message);
            } else if (!state.searches) {
                html = '<span class="ff-muted">' + esc(hint) + '</span>';
            } else {
                var needs = this.estimate(state.searches), left = Quota.left();
                parts.push('≈ <b>' + needs + '</b> SerpApi ' + (needs === 1 ? 'search' : 'searches'));
                if (left !== null) {
                    parts.push('<span class="' + (left < needs ? 'ff-short' : 'ff-muted') + '" title="' + esc(Quota.title()) + '">' + left + ' left</span>');
                    state.short = left < needs;
                }
                html = parts.join(' · ');
            }
            $('#ffSize').html(html).toggleClass('over', state.over || !!state.message || !!state.short);
            state.hint = hint;
            this.state = state;

            var more = this.moreCount();
            $('#ffMoreCount').text(more ? '(' + more + ')' : '');
            this.checkPassengers();
            this.checkAirlines();
        },

        checkPassengers: function () {
            var adults = this.number('#ffAdults') || 0, children = this.number('#ffChildren') || 0;
            var lap = this.number('#ffInfLap') || 0, seat = this.number('#ffInfSeat') || 0;
            var total = adults + children + lap + seat, max = LIMITS.max_passengers || 9, msg = '';
            if (total > max) {
                msg = 'At most ' + max + ' passengers in total (now ' + total + ').';
            } else if (lap > adults) {
                msg = 'Each infant on a lap needs an adult: at most ' + adults + ' on lap.';
            } else if (adults < 1) {
                msg = 'At least 1 adult.';
            }
            var infants = lap + seat, bits = [plural(adults, 'adult')];
            if (children) {
                bits.push(children === 1 ? '1 child' : children + ' children');
            }
            if (infants) {
                bits.push(plural(infants, 'infant'));
            }
            $('#ffPaxText').text(bits.length > 2 ? plural(total, 'passenger') : bits.join(', '));
            $('#ffPaxMsg').text(msg);
            $('[data-pop="#ffPaxPop"]').toggleClass('invalid', msg !== '');
        },

        checkAirlines: function () {
            var include = $.trim($('#ffInclude').val()), exclude = $.trim($('#ffExclude').val());
            var alliances = $('input[name="alliances[]"]:checked').length;
            $('#ffAirlineMsg').text((include || alliances) && exclude ? 'Use either airlines to include (or an alliance) or airlines to exclude, not both.' : '');
        },

        submit: function (e) {
            this.update();
            var state = this.state || {};
            if (state.over || state.empty) {
                e.preventDefault();
                toastr.error(state.message || (state.hint ? state.hint + ' first.' : 'Check the search.'));
                return;
            }
            var $button = $('#ffSubmit');
            $button.data('html', $button.html()).prop('disabled', true)
                .html('<span class="spinner-border spinner-border-sm mr-1" role="status"></span> Searching…');
        },

        resetSubmit: function () {
            var $button = $('#ffSubmit');
            if ($button.data('html')) {
                $button.prop('disabled', false).html($button.data('html'));
            }
        }
    };

    /* =====================================================================================================
     * Results page
     * ===================================================================================================== */
    function copyText(text) {
        var legacy = function () {
            return new Promise(function (resolve, reject) {
                var area = document.createElement('textarea');
                area.value = text;
                area.setAttribute('readonly', '');
                area.style.position = 'fixed';
                area.style.top = '0';
                area.style.opacity = '0';
                document.body.appendChild(area);
                area.select();
                var ok = false;
                try {
                    ok = document.execCommand('copy');
                } catch (err) {
                    ok = false;
                }
                document.body.removeChild(area);
                if (ok) {
                    resolve();
                } else {
                    reject(new Error('copy failed'));
                }
            });
        };
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text).catch(legacy);
        }

        return legacy();
    }

    var Results = {
        init: function () {
            if (CFG.statusUrl && !CFG.finished) {
                this.start();
            }

            $(document).on('click', '.ff-copy', function () {
                var $button = $(this);
                var text = $('#' + $button.attr('data-copy')).val();
                copyText(text).then(function () {
                    toastr.success('Copied. Paste it into Amadeus or your notes and re-check the price.');
                    var html = $button.html();
                    $button.html('<i class="fa fa-check"></i> Copied');
                    setTimeout(function () { $button.html(html); }, 1800);
                }, function () {
                    toastr.error('Copy did not work in this browser: the text is shown below, copy it by hand.');
                    $('#' + $button.attr('data-copy')).removeClass('d-none').trigger('select');
                });
            });

            var $table = $('#ffTable');
            if ($table.length && $.fn.DataTable) {
                var noSort = $table.find('thead th.no-sort').map(function () { return $(this).index(); }).get();
                var table = $table.DataTable({
                    paging: false,
                    searching: false,
                    info: false,
                    autoWidth: false,
                    order: [],
                    columnDefs: [{ orderable: false, targets: noSort }]
                });
                $table.on('click', '.ff-details-btn', function () {
                    var $tr = $(this).closest('tr');
                    var row = table.row($tr);
                    if (row.child.isShown()) {
                        row.child.hide();
                        $(this).attr('aria-expanded', 'false').find('i').attr('class', 'fa fa-chevron-down');
                    } else {
                        row.child('<div class="ff-child">' + $tr.find('.ff-details-src').html() + '</div>').show();
                        $(this).attr('aria-expanded', 'true').find('i').attr('class', 'fa fa-chevron-up');
                    }
                });
            }
        },

        /**
         * The page starts its own search: POST run makes the server search inside that request (no queue), and
         * answers when the search is over. Meanwhile status shows the progress; it also tells the end when the
         * run request is cut (proxy time-out, network), because the server goes on searching anyway.
         */
        start: function () {
            var self = this, over = false, stopped = false;
            var finish = function () {
                if (over) {
                    return;
                }
                over = true;
                $('#ffStatus').text('Finished: loading the results…');
                window.location.reload();
            };
            var sessionEnded = function () {
                stopped = true;
                $('#ffStatus').text('Your session ended');
                $('#ffNote').text('Log in again, then open this search from the search history.');
            };

            if (CFG.runUrl && CFG.status === 'queued') {
                $.ajax({
                    url: CFG.runUrl,
                    method: 'POST',
                    dataType: 'json',
                    headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') }
                }).done(function (s) {
                    self.show(s);
                    if (s.finished) {
                        finish();
                    }
                }).fail(function (xhr) {
                    if (xhr.status === 401 || xhr.status === 419) {
                        sessionEnded();
                    }
                    // anything else (time-out of a proxy, network): the status checks below tell how it ends
                });
            }

            var delay = 1500;
            var tick = function () {
                if (over || stopped) {
                    return;
                }
                $.getJSON(CFG.statusUrl).done(function (s) {
                    self.show(s);
                    if (s.finished) {
                        finish();
                        return;
                    }
                    delay = 1500;
                    setTimeout(tick, delay);
                }).fail(function (xhr) {
                    if (xhr.status === 401 || xhr.status === 419) {
                        sessionEnded();
                        return;
                    }
                    delay = Math.min(delay * 2, 15000);
                    setTimeout(tick, delay);
                });
            };
            setTimeout(tick, 1200);
        },

        show: function (s) {
            var pct = s.total > 0 ? Math.min(100, Math.round(s.done * 100 / s.total)) : 0;
            $('#ffBar').css('width', Math.max(5, pct) + '%').attr('aria-valuenow', pct);
            $('#ffDone').text(s.total > 0 ? s.done + ' / ' + s.total + ' searches done' : '');
            if (s.note) {
                $('#ffNote').text(s.note);
            }
        }
    };

    $(function () {
        bindAutocomplete();
        if (CFG.page === 'create') {
            Form.init();
        } else if (CFG.page === 'show') {
            Results.init();
        }
    });
})(jQuery);
