const CATEGORY_FILTER_SLIDE_DURATION = 200;

function buildCategoryFilterChildList($template, children) {
    let $list = $($template.prop('content').firstElementChild.cloneNode(true));
    let rowHtml = $list.children('li').first().prop('outerHTML');

    $list.empty();

    children.forEach(function (child) {
        let $row = $(rowHtml.replace(/__ID__/g, String(parseInt(child.id, 10))));

        $row.find('[data-category-name]').text(child.text);

        if (!child.has_children) {
            $row.removeAttr('data-has-children');
            $row.find('[data-category-arrow]').remove();
        }

        $list.append($row);
    });

    return $list;
}

$(document).on('change', '.category-collapse-wrap[data-children-url] li[data-has-children] > .category-header input[type="checkbox"]', function () {
    let $checkbox = $(this);
    let $item = $checkbox.closest('li');
    let $tree = $item.closest('.category-collapse-wrap');

    if (!$checkbox.is(':checked') || $item.children('ul').length > 0 || $item.data('childrenRequested')) {
        return;
    }

    let level = $item.parentsUntil($tree, 'li').length + 1;
    let $template = $tree.children('template[data-category-filter-level="' + level + '"]');

    if ($template.length === 0) {
        return;
    }

    $item.data('childrenRequested', true);

    $.get($tree.data('children-url'), { parent_id: $checkbox.val() })
        .done(function (children) {
            if (!Array.isArray(children) || children.length === 0) {
                return;
            }

            let $list = buildCategoryFilterChildList($template, children).hide();

            $item.append($list);

            if ($checkbox.is(':checked')) {
                $list.slideDown(CATEGORY_FILTER_SLIDE_DURATION);
            }
        })
        .fail(function () {
            $item.removeData('childrenRequested');
        });
});
