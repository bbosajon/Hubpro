"use strict";

$(document).ready(function () {
    const $form = $(".analytics-filter-form");

    $("[data-report-hint]")
        .on("focusin", function () {
            $(this).tooltip("show");
        })
        .on("focusout", function () {
            $(this).tooltip("hide");
        });

    $form.find("[data-report-period]").on("change", function () {
        const isCustom = $(this).val() === "custom_date";
        $form.find("[data-report-interval-input]").val("");
        $form.find("[data-report-custom-range]").toggleClass("d-none", !isCustom);
        if (!isCustom) {
            $form.trigger("submit");
        }
    });

    $form.find("[data-report-date]").on("change", function () {
        const filled = $form.find("[data-report-date]").filter(function () {
            return $(this).val();
        }).length;
        if (filled === 2) {
            $form.find("[data-report-interval-input]").val("");
            $form.trigger("submit");
        }
    });

    $form.find("[data-report-submit]").on("change", function () {
        $form.trigger("submit");
    });

    $("[data-report-interval]").on("change", function () {
        $form.find("[data-report-interval-input]").val($(this).val());
        $form.trigger("submit");
    });

    $("[data-report-interval-button]").on("click", function () {
        $form.find("[data-report-interval-input]").val($(this).data("report-interval-button"));
        $form.trigger("submit");
    });

    $("[data-report-auto-submit]").on("change", function () {
        $(this).closest("form").trigger("submit");
    });

    $("[data-report-ranking]").on("click", function () {
        $form.find("[data-report-ranking-input]").val($(this).data("report-ranking"));
        $form.trigger("submit");
    });

    $("[data-panel-tab]").on("click", function () {
        const group = $(this).data("panel-group");
        const key = $(this).data("panel-tab");
        $("[data-panel-tab][data-panel-group='" + group + "']").removeClass("active").attr("aria-selected", "false");
        $(this).addClass("active").attr("aria-selected", "true");
        $("[data-panel][data-panel-group='" + group + "']").each(function () {
            $(this).toggleClass("d-none", $(this).data("panel") !== key);
        });
        $("[data-panel-label][data-panel-group='" + group + "']").text($(this).data("panel-title") || $(this).text());
    });

    if (typeof ApexCharts === "undefined") {
        return;
    }

    const fullValue = function (value, isMoney, currency) {
        if (value === null || value === undefined) {
            return "-";
        }
        if (!Number.isFinite(value)) {
            value = 0;
        }
        const text = (Math.round(Math.abs(value) * 100) / 100).toLocaleString("en-US", { maximumFractionDigits: 2 });
        return (value < 0 ? "-" : "") + (isMoney ? currency : "") + text;
    };

    const xAxisLabels = function (element, categoryCount) {
        const labelWidth = 44;
        const fitting = Math.max(2, Math.floor(element.clientWidth / labelWidth));
        return {
            tickAmount: categoryCount > fitting ? fitting : undefined,
            labels: { style: { colors: "#94a3b8", fontSize: "11px" }, hideOverlappingLabels: true, rotate: -45, trim: false },
        };
    };

    const cappedColumnWidth = function (element, config) {
        const defaultPercent = 45;
        const slotWidth = element.clientWidth / Math.max(config.labels.length, 1);
        if (!config.maxColumnWidth || slotWidth <= 0) {
            return defaultPercent + "%";
        }
        return Math.min(defaultPercent, config.maxColumnWidth / slotWidth * 100) + "%";
    };

    const valueBounds = function (seriesList) {
        return seriesList.reduce(function (bounds, series) {
            return (series.data || []).reduce(function (seriesBounds, point) {
                const value = Number(point && typeof point === "object" ? point.y : point);
                return Number.isFinite(value)
                    ? { lowest: Math.min(seriesBounds.lowest, value), highest: Math.max(seriesBounds.highest, value) }
                    : seriesBounds;
            }, bounds);
        }, { lowest: 0, highest: 0 });
    };

    const niceScale = function (value) {
        const magnitude = Math.pow(10, Math.floor(Math.log10(value)));
        const steps = [[1, 5], [1.2, 4], [1.5, 3], [2, 4], [2.5, 5], [3, 3], [4, 4], [5, 5], [6, 3], [8, 4], [10, 5]];
        const step = steps.find(function (candidate) {
            return candidate[0] * magnitude >= value;
        });
        const ceiling = step[0] * magnitude;
        const tickAmount = ceiling < 5 ? Math.max(1, Math.ceil(ceiling)) : step[1];
        return { max: Math.max(ceiling, tickAmount), tickAmount: tickAmount };
    };

    const yAxisRange = function (seriesList) {
        const bounds = valueBounds(seriesList);
        if (bounds.lowest >= 0 && bounds.highest <= 0) {
            return { min: 0, max: 1, tickAmount: 1 };
        }
        if (bounds.lowest >= 0) {
            const scale = niceScale(bounds.highest);
            return { min: 0, max: scale.max, tickAmount: scale.tickAmount };
        }
        if (bounds.highest <= 0) {
            const scale = niceScale(-bounds.lowest);
            return { min: -scale.max, max: 0, tickAmount: scale.tickAmount };
        }
        const scale = niceScale(Math.max(bounds.highest, -bounds.lowest));
        const step = scale.max / scale.tickAmount;
        const stepsBelowZero = Math.ceil(-bounds.lowest / step);
        const stepsAboveZero = Math.ceil(bounds.highest / step);
        return { min: -stepsBelowZero * step, max: stepsAboveZero * step, tickAmount: stepsBelowZero + stepsAboveZero };
    };

    const chartGrid = { borderColor: "#f1f5f9", strokeDashArray: 4, padding: { left: 24, right: 8 } };

    const visibleBars = function (bars) {
        const highest = valueBounds(bars);
        const sliver = Math.max(Math.abs(highest.lowest), Math.abs(highest.highest)) * 0.015;
        return bars.map(function (bar) {
            return Object.assign({}, bar, {
                data: (bar.data || []).map(function (value) {
                    const number = Number(value);
                    return number !== 0 && Math.abs(number) < sliver ? Math.sign(number) * sliver : value;
                }),
            });
        });
    };

    const growthHtml = function (growth) {
        const arrow = growth.direction === "up" ? '<i class="fi fi-rr-arrow-small-up"></i>' : growth.direction === "down" ? '<i class="fi fi-rr-arrow-small-down"></i>' : "";
        return arrow + " " + growth.text;
    };

    document.querySelectorAll("[data-report-chart]").forEach(function (element) {
        const config = JSON.parse(element.dataset.reportChart);
        config.height = Number(element.dataset.chartHeight) || config.height;
        const id = element.id;
        let activeTab = config.tab;

        const isMoney = function () {
            return config.money ? !!config.money[activeTab] : false;
        };

        const buildSeries = function () {
            return [{ name: config.currentLabel, data: config.series[activeTab].current }];
        };

        if (config.type === "donut") {
            const donut = new ApexCharts(element, {
                chart: { type: "donut", height: config.height || 260, fontFamily: "inherit" },
                series: config.values,
                labels: config.labels,
                colors: config.colors,
                legend: { show: false },
                dataLabels: { enabled: false },
                stroke: { width: 2 },
                plotOptions: { pie: { donut: { size: "72%" } } },
                tooltip: { y: { formatter: function (value) { return fullValue(value, !!config.isMoney, config.currency); } } },
            });
            donut.render();
            return;
        }

        if (config.type === "bar-lines") {
            const lines = new ApexCharts(element, {
                chart: { type: "area", height: config.height || 300, toolbar: { show: false }, zoom: { enabled: false }, fontFamily: "inherit" },
                series: config.lines,
                colors: config.colors,
                stroke: { curve: "smooth", width: 2.5 },
                fill: { type: "gradient", gradient: { shadeIntensity: 1, opacityFrom: 0.12, opacityTo: 0.01, stops: [0, 100] } },
                dataLabels: { enabled: false },
                legend: { show: true, showForSingleSeries: true, position: "top", horizontalAlign: "left" },
                grid: chartGrid,
                xaxis: Object.assign({ categories: config.labels, axisBorder: { show: false }, axisTicks: { show: false } }, xAxisLabels(element, config.labels.length)),
                yaxis: Object.assign({ labels: { style: { colors: "#94a3b8", fontSize: "11px" }, formatter: function (value) { return fullValue(value, !!config.isMoney, config.currency); } } }, yAxisRange(config.lines)),
                tooltip: { y: { formatter: function (value) { return fullValue(value, !!config.isMoney, config.currency); } } },
            });
            lines.render();
            return;
        }

        if (config.type === "bar") {
            const bar = new ApexCharts(element, {
                chart: { type: "bar", height: config.height || 300, stacked: !!config.stacked, toolbar: { show: false }, fontFamily: "inherit" },
                series: visibleBars(config.bars),
                colors: config.colors,
                plotOptions: { bar: { columnWidth: cappedColumnWidth(element, config), borderRadius: 3 } },
                dataLabels: { enabled: false },
                legend: { show: !!config.legend, position: "top", horizontalAlign: "left" },
                grid: chartGrid,
                xaxis: Object.assign({ categories: config.labels, axisBorder: { show: false }, axisTicks: { show: false } }, xAxisLabels(element, config.labels.length)),
                yaxis: Object.assign({ labels: { style: { colors: "#94a3b8", fontSize: "11px" }, formatter: function (value) { return fullValue(value, !!config.isMoney, config.currency); } } }, yAxisRange(config.bars)),
                tooltip: {
                    y: {
                        formatter: function (value, options) {
                            const original = options && config.bars[options.seriesIndex] ? Number(config.bars[options.seriesIndex].data[options.dataPointIndex]) : value;
                            return fullValue(original, !!config.isMoney, config.currency);
                        },
                    },
                },
            });
            bar.render();
            return;
        }

        const trendYAxis = function (seriesList) {
            return Object.assign({ labels: { style: { colors: "#94a3b8", fontSize: "11px" }, formatter: function (value) { return fullValue(value, isMoney(), config.currency); } } }, yAxisRange(seriesList));
        };

        const redrawSeries = function () {
            const series = buildSeries();
            chart.updateOptions({ series: series, yaxis: trendYAxis(series) });
        };

        const chart = new ApexCharts(element, {
            chart: { type: "area", height: config.height || 280, toolbar: { show: false }, zoom: { enabled: false }, fontFamily: "inherit" },
            series: buildSeries(),
            colors: [config.color || "#0ea5e9"],
            stroke: { curve: "smooth", width: 2.5 },
            fill: { type: "gradient", gradient: { shadeIntensity: 1, opacityFrom: 0.18, opacityTo: 0.02, stops: [0, 100] } },
            dataLabels: { enabled: false },
            legend: { show: false },
            grid: chartGrid,
            xaxis: Object.assign({ categories: config.labels, axisBorder: { show: false }, axisTicks: { show: false } }, xAxisLabels(element, config.labels.length)),
            yaxis: trendYAxis(buildSeries()),
            tooltip: { y: { formatter: function (value) { return fullValue(value, isMoney(), config.currency); } } },
        });
        chart.render();

        $("[data-chart-tab][data-chart-target='" + id + "']").on("click", function () {
            activeTab = $(this).data("chart-tab");
            $("[data-chart-tab][data-chart-target='" + id + "']").removeClass("active").attr("aria-selected", "false");
            $(this).addClass("active").attr("aria-selected", "true");
            redrawSeries();
            if (config.headline && config.headline[activeTab]) {
                $("[data-chart-title='" + id + "']").text(config.tabs[activeTab]);
                $("[data-chart-value='" + id + "']").text(config.headline[activeTab].value).attr("title", config.headline[activeTab].title || "");
                $("[data-chart-growth='" + id + "'] .bo-growth")
                    .attr("class", "bo-growth bo-growth--" + config.headline[activeTab].growth.tone)
                    .html(growthHtml(config.headline[activeTab].growth));
            }
        });
    });
});
