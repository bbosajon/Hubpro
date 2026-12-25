<div data-bs-toggle="modal" data-bs-target="#review-view-modal"
     data-review-id="{{ $modalData['id'] }}" data-rating="{{ $modalData['rating'] }}" data-comment="{{ $modalData['comment'] }}" data-date="{{ $modalData['date'] }}" data-time="{{ $modalData['time'] }}"
     data-customer-name="{{ $modalData['customerName'] }}" data-customer-image="{{ $modalData['customerImage'] }}"
     data-product-name="{{ $modalData['productName'] }}" data-product-deleted="{{ $modalData['productDeleted'] }}" data-product-deleted-text="{{ translate('Product has been deleted') }}" data-product-image="{{ $modalData['productImage'] }}"
     data-attachments="{{ $modalData['attachments'] }}"
     data-order-lines="{{ $modalData['orderLines'] }}"
     data-replies="{{ $modalData['replies'] }}">
    <a class="btn btn-outline-info icon-btn" data-bs-title="{{ translate('View') }}" data-bs-toggle="tooltip"><i class="fi fi-rr-eye"></i></a>
</div>
