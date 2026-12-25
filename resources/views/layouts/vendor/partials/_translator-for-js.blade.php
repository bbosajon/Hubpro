<span id="call-demo-message" data-text="{{translate('This option is disabled for demo').'!'}}"></span>
<span id="get-update-status-message"
      data-text="{{translate('Status updated successfully')}}"
      data-error="{{translate('Status update failed')}}">
</span>
<span id="get-update-success-message" data-text="{{translate('Updated successfully')}}"></span>
<span id="get-extension-text-message" data-text="{{translate('Extension')}}"></span>
<span id="get-deleted-message" data-text="{{translate('Deleted successfully')}}"></span>
<span id="get-confirm-and-cancel-button-text" data-sure ="{{translate('Are you sure').'?'}}"
      data-delete-text="{{translate('Once deleted you will not be able to recover this').'!'}}"
      data-confirm="{{translate('Yes')}}" data-cancel="{{translate('No')}}"></span>
<span id="get-confirm-and-cancel-button-text-for-delete" data-sure ="{{translate('Are you sure you want to delete this').'?'}}"
      data-text="{{translate('You will not be able to revert this').'!'}}"
      data-confirm="{{translate('Yes, Delete it')}}" data-cancel="{{translate('Cancel')}}"></span>
<span id="get-confirm-and-cancel-button-text-for-blog-category-delete" data-sure ="{{translate('Are you sure you want to delete this category').'?'}}"
      data-image = "{{dynamicAsset(path: 'public/assets/back-end/img/delete-blog-category.png')}}"
      data-text="{{translate('Deleting removes it from the Category list permanently.').'!'}}"
      data-confirm="{{translate('Yes Delete')}}" data-cancel="{{translate('Not Now')}}" data-cancel-color="#F4F4F4" data-confirm-color="#FF6767"></span>
<span id="get-copy-to-clipboard" data-success="{{translate('Copied to clipboard')}}"></span>
<span id="get-input-file-text" data-error="{{translate('The file upload field is required')}}"></span>
<span id="get-success-text" data-success="{{translate('Updated successfully')}}"></span>
<span id="get-email-and-otp-verification-info-message" data-info="{{translate('Both Phone & Email verification cannot be active at a time')}}"></span>
<span id="get-select-country-text" data-text="{{ translate('Select Country') }}"></span>
<span id="get-date-range-message" data-error="{{ translate('Invalid date range').'!'}}"></span>
<span id="get-minimum-amount-message" data-error="{{ translate('Minimum amount cannot be greater than maximum amount').'!'}}"></span>
<span id="get-file-upload-field-required-message" data-error="{{ translate('The file upload field is required').'!'}}"></span>
<span id="get-unexpected-error-message" data-error="{{ translate('Something went wrong. Please try again.') }}"></span>
<span id="select-minimum-one-box-message" data-warning="{{ translate('Select minimum one selection box')}}"></span>
<span id="get-product-status-message" data-error="{{translate('Status update failed').'.'.' '.translate('Product must be approved').'.'}}"></span>
<span id="get-featured-status-message" data-success="{{translate('Featured status updated successfully')}}"></span>
<span id="get-multiple-image-text"
      data-on-extension-err="{{ translate('Please only input a png or jpg type file')}}"
      data-on-size-err="{{ translate('File size is too large')}}">
</span>

<span id="get-logout-text" data-title="{{translate('Do you want to sign out').'?'}}"
      data-confirm="{{translate('Yes')}}" data-cancel="{{translate('No')}}"
      data-deny="{{translate('Do not Logout')}}"></span>
<span id="get-select-product-text" data-text="{{translate('Select Product')}}"></span>
<span id="change-language-message" data-text="{{translate('Want to change this language').'?'}}"></span>
<span id="get-quantity-check-message" data-warning="{{translate('Please enter a valid integer for current stock')}}"></span>
<span id="password-error-message" data-max-character="{{translate('At least 8 characters').'.'}}" data-uppercase-character="{{translate('At least one uppercase letter').'(A...Z)'.'.'}}" data-lowercase-character="{{translate('At least one lowercase letter').'(a...z)'.'.'}}"
      data-number="{{translate('At least one number').'(0...9)'.'.'}}" data-symbol="{{translate('At least one symbol').'(!...%)'.'.'}}"></span>
<span id="get-example-text" data-example="{{translate('Ex')}}"></span>
<span id="download-path-not-found-message" data-message="{{translate('Not found').'!!!'}}"></span>
<span id="get-product-stock-message"
      data-out-of-stock="{{translate('Out of Stock').'.'.translate('Please check your inventory and update')}}"
      data-limited-stock="{{ translate('There is not enough quantity in stock').'.'.translate('Please check your inventory')}}">
</span>

<span id="get-sweet-alert-messages"
      data-are-you-sure="{{ translate('Are you sure') }}"
      data-cancel="{{ translate('Cancel') }}"
      data-confirm="{{ translate('Confirm') }}"
>
</span>

<span id="get-decimal-point" data-decimal-point="{{ getMoneyDecimals() }}"></span>
<span id="imageUploadMaxSize" data-max-size="{{ getFileUploadMaxSize() }}"></span>
<span id="message-loading-word" data-text="{{ translate('Loading') }}"></span>
<span id="message-ai-regenerate" data-text="{{ translate('Re-generate') }}"></span>
<span id="message-ai-assistant" data-text="{{ translate('AI Assistant') }}"></span>
<span id="message-ai-upload-analyze-image" data-text="{{ translate('Upload & Analyze Image') }}"></span>
<span id="message-ai-generate-product-title" data-text="{{ translate('Generate Product Name') }}"></span>
<span id="message-ai-generating" data-text="{{ translate('Generating') }}"></span>
<span id="message-ai-generate-product" data-text="{{ translate('Generate Product') }}"></span>
