<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{$direction}}"
      style="text-align: {{$direction === "rtl" ? 'right' : 'left'}};"
      xmlns="http://www.w3.org/1999/html">
<head>
    <meta charset="UTF-8">
    <title>{{ translate('Invoice')}}</title>
    <meta http-equiv="Content-Type" content="text/html;"/>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @include('shared.invoice._style')
</head>
<body>
<div class="main-content">
    <table class="table">
        <tbody>
        <tr>
            <td class="text-left p-2">
                <h1 class="fs-20 mb-2">{{ translate('INVOICE') }}</h1>
            </td>
            <td class="text-right p-2">
                @if(isset($invoiceSettings['invoice_logo_status']) && $invoiceSettings['invoice_logo_status'] == 1)
                    @if(isset($invoiceSettings['invoice_logo_type']) && $invoiceSettings['invoice_logo_type'] == 'default')
                        <img height="30"
                             src="{{ getStorageImages(path: $companyWebLogoPng, type:'backend-logo') }}"
                             alt="" class="logo">
                    @elseif(isset($invoiceSettings['invoice_logo_type']) && $invoiceSettings['invoice_logo_type'] == 'custom' && isset($invoiceSettings['image']))
                        <img height="30"
                             src="{{ getStorageImages(path: imagePathProcessing(imageData:  $invoiceSettings['image'], path:'company'), type: 'backend-logo') }}"
                             alt="" class="logo">
                    @endif
                @endif
            </td>
        </tr>
        <tr>
            <td class="text-left px-2">
                <table>
                    <tbody>
                    <tr>
                        <td>
                            <p>{{ translate('Invoice Date') }} : <span
                                    class="text-dark fw-semibold">{{date('M d ,Y',strtotime($order['created_at']))}}</span>
                            </p>
                        </td>
                        @if($order['seller_is']!='admin' && isset($order['seller']) && $order['seller']->gst != null)
                            <td>
                                <p>{{ translate('GST') }} : <span
                                        class="text-dark fw-semibold">{{ $order['seller']->gst }}</span></p>
                            </td>
                        @endif
                    </tr>
                    </tbody>
                </table>
            </td>
            <td class="text-right px-2">
                <p class="text-dark p-0">{{ $shopAddress }}</p>
                @if(isset($invoiceSettings['business_identity_status']) && $invoiceSettings['business_identity_status'])
                    <p class="text-dark p-0">
                        <span class="fw-semibold">{{ $invoiceSettings['business_identity'] }}</span>
                        : {{ $invoiceSettings['business_identity_value'] }}
                    </p>
                @endif
            </td>
        </tr>
        </tbody>
    </table>
    <table class="table mb-3">
        <tbody>
        <tr>
            <td colspan="3" class="p-2"></td>
        </tr>
        <tr>
            <td colspan="3" class="border-dashed-top px-2"></td>
        </tr>
        <tr>
            <td colspan="3" class="p-1"></td>
        </tr>
        <tr>
            <td class="text-left" colspan="2">
                <table>
                    <tbody>
                    <tr>
                        <td class="px-2 pt-1 pb-1">{{ translate('Order Id') }}</td>
                        <td class="px-2 pt-1 pb-1">: <span class="text-dark">#{{ $order->id }}</span></td>
                    </tr>
                    <tr>
                        <td class="px-2 pt-1 pb-1">{{ translate('Status') }}</td>
                        <td class="px-2 pt-1 pb-1">: <span class="text-dark"> {{ ucfirst(str_replace('_',' ', $order->order_status)) }}</span></td>
                    </tr>
                    <tr>
                        <td class="px-2 pt-1 pb-1">{{ translate('Date') }}</td>
                        <td class="px-2 pt-1 pb-1">: <span
                                class="text-dark">{{date('M d, Y',strtotime($order['created_at']))}}</span></td>
                    </tr>
                    </tbody>
                </table>
            </td>
            <td class="text-right">
                <table class="table text-right">
                    <tbody>
                    <tr>
                        <td class="px-2 pt-1 pb-1 text-right">
                            <p>{{ translate('Invoice of') }} {{' ( '.$currencyCode.' )'}}</p>
                        </td>
                    </tr>
                    <tr>
                        <td class="px-2 pt-1 pb-1 text-right">
                            <h5 class="fs-11">
                                {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $orderTotalPriceSummary['totalAmount']), currencyCode: getCurrencyCode()) }}
                            </h5>
                        </td>
                    </tr>
                    </tbody>
                </table>
            </td>
        </tr>
        <tr>
            <td colspan="3" class="p-1"></td>
        </tr>
        <tr>
            <td colspan="3" class="border-dashed-top p-2"></td>
        </tr>

        <tr>
            <td colspan="3">
                <table class="table">
                    <tbody>
                    <tr>
                        <td class="vertical-align-top">
                            <table>
                                <tbody>
                                <tr>
                                    <td class="px-2" colspan="3">
                                        <h5>{{ translate('Payment Information') }}</h5>
                                    </td>
                                </tr>
                                <tr>
                                    <td class="px-2 pt-1 pb-1">{{ translate('Method') }}</td>
                                    <td class="pt-1 pb-1">:</td>
                                    <td class="px-2 pt-1 pb-1"><span
                                            class="text-dark">{{ str_replace('_',' ',$order->payment_method) }}</span>
                                    </td>
                                </tr>
                                @if(!empty($order->transaction_ref))
                                    <tr>
                                        <td class="px-2 pt-1 pb-1">{{ translate('Reference ID') }}</td>
                                        <td class="pt-1 pb-1">:</td>
                                        <td class="px-2 pt-1 pb-1"><span
                                                class="text-dark">{{ $order->transaction_ref }}</span></td>
                                    </tr>
                                @endif
                                @if($order->offlinePayments)
                                    @foreach ($order->offlinePayments?->payment_info as $key=>$item)
                                        @if (isset($item) && $key != 'method_id')
                                            <tr>
                                                <td class="px-2 pt-1 pb-1">{{ str_replace('_',' ',$key) }}</td>
                                                <td class="pt-1 pb-1">:</td>
                                                <td class="px-2 pt-1 pb-1"><span class="text-dark">{{ $item }}</span>
                                                </td>
                                            </tr>
                                        @endif
                                    @endforeach
                                @endif
                                @if($order['edited_status'] == 1 && ($order?->latestEditHistory?->order_due_payment_status == "paid" || $order?->latestEditHistory?->order_due_payment_status == "cash_on_delivery"))
                                    <tr>
                                        <td colspan="3" class="px-2 pt-1 pb-1">
                                            <strong> {{ translate('Another Payment Info') }} </strong>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="px-2 pt-1 pb-1">{{ translate('Status') }}</td>
                                        <td class="pt-1 pb-1">:</td>
                                        <td class="px-2 pt-1 pb-1"><span
                                                class="text-success">{{ translate($order?->latestEditHistory?->order_due_payment_status) }}</span>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="px-2 pt-1 pb-1">{{ translate('Method') }}</td>
                                        <td class="pt-1 pb-1">:</td>
                                        <td class="px-2 pt-1 pb-1"><span
                                                class="text-dark">{{str_replace('_',' ',$order?->latestEditHistory?->order_due_payment_method)}}</span>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="px-2 pt-1 pb-1">{{ translate('Due amount') }}</td>
                                        <td class="pt-1 pb-1">:</td>
                                        <td class="px-2 pt-1 pb-1"><span
                                                class="text-dark">{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $order?->latestEditHistory?->order_due_amount), currencyCode: getCurrencyCode()) }}</span>
                                        </td>
                                    </tr>
                                @elseif($order->edited_status == 1 && $order?->latestEditHistory?->order_return_payment_status == "returned")
                                    <tr>
                                        <td colspan="3" class="px-2 pt-1 pb-1">
                                            <strong>{{ translate('Amount to be returned') }} </strong>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="px-2 pt-1 pb-1">{{ translate('After editing your product list you will return') }} {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $order?->latestEditHistory?->order_return_amount), currencyCode: getCurrencyCode())  }}</td>
                                    </tr>
                                @endif
                                </tbody>
                            </table>
                        </td>
                        @if($hasBillingAddress)
                        <td class="vertical-align-top border-{{$direction === "rtl" ? 'right' : 'left'}}">
                            <table>
                                <tbody>
                                    <tr>
                                        <td class="px-2" colspan="3">
                                            <h5>{{ translate('Billing address') }} <span class="fw-normal">({{ $billingAddressTypeLabel }})</span>
                                            </h5>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="px-2 pt-1 pb-1">{{ translate('Name') }}</td>
                                        <td class="pt-1 pb-1">:</td>
                                        <td class="px-2 pt-1 pb-1">
                                            {{ $billingAddress->contact_person_name }}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="px-2 pt-1 pb-1">{{ translate('Phone') }}</td>
                                        <td class="pt-1 pb-1">:</td>
                                        <td class="px-2 pt-1 pb-1"><span
                                                class="text-dark">{{ $billingAddress->phone }}</span></td>
                                    </tr>
                                    <tr>
                                        <td class="px-2 pt-1 pb-1 text-nowrap">{{ translate('City / Zip') }}</td>
                                        <td class="pt-1 pb-1">:</td>
                                        <td class="px-2 pt-1 pb-1"><span
                                                class="text-dark">{{ $billingAddress->city }} {{ $billingAddress->zip }}</span>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="px-2 pt-1 pb-1">{{ translate('Address') }}</td>
                                        <td class="pt-1 pb-1">:</td>
                                        <td class="px-2 pt-1 pb-1"><span
                                                class="text-dark">{{ $billingAddress->address }}</span></td>
                                    </tr>
                                </tbody>
                            </table>
                        </td>
                        @endif
                        <td class="vertical-align-top border-{{$direction === "rtl" ? 'right' : 'left'}}">
                            <table>
                                <tbody>
                                @if($hasShippingAddress)
                                    <tr>
                                        <td class="px-2" colspan="3">
                                            <h5>{{ translate('Shipping address') }} <span class="fw-normal">({{ $shippingAddressTypeLabel }})</span>
                                            </h5>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="px-2 pt-1 pb-1">{{ translate('Name') }}</td>
                                        <td class="pt-1 pb-1">:</td>
                                        <td class="px-2 pt-1 pb-1">
                                            {{ $shippingAddress->contact_person_name }}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="px-2 pt-1 pb-1">{{ translate('Phone') }}</td>
                                        <td class="pt-1 pb-1">:</td>
                                        <td class="px-2 pt-1 pb-1"><span class="text-dark">{{ $shippingAddress->phone }}</span>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="px-2 pt-1 pb-1 text-nowrap">{{ translate('City / Zip') }}</td>
                                        <td class="pt-1 pb-1">:</td>
                                        <td class="px-2 pt-1 pb-1"><span
                                                class="text-dark">{{ $shippingAddress->city }} {{ $shippingAddress->zip }}</span></td>
                                    </tr>
                                    <tr>
                                        <td class="px-2 pt-1 pb-1">{{ translate('Address') }}</td>
                                        <td class="pt-1 pb-1">:</td>
                                        <td class="px-2 pt-1 pb-1"><span
                                                class="text-dark">{{ $shippingAddress->address }}</span></td>
                                    </tr>
                                @else
                                    <tr>
                                        <td class="px-2" colspan="3">
                                            <h5>{{ translate('Customer Information') }}</h5>
                                        </td>
                                    </tr>
                                    @if($order->is_guest)
                                        <tr>
                                            <td class="px-2 pt-1 pb-1">{{ translate('Name') }}</td>
                                            <td class="pt-1 pb-1">:</td>
                                            <td class="px-2 pt-1 pb-1"><span
                                                    class="text-danger">{{translate('Guest User')}}</span></td>
                                        </tr>
                                    @else
                                        <tr>
                                            <td class="px-2 pt-1 pb-1">{{ translate('Name') }}</td>
                                            <td class="pt-1 pb-1">:</td>
                                            <td class="px-2 pt-1 pb-1"><span
                                                    class="text-danger">{{ $order->customer !=null? $order->customer['f_name'].' '.$order->customer['l_name']:translate('Not found') }}</span>
                                            </td>
                                        </tr>
                                    @endif
                                    @if (isset($order->customer) && $order->customer['id']!=0)
                                        <tr>
                                            <td class="px-2 pt-1 pb-1">{{ translate('Email') }}</td>
                                            <td class="pt-1 pb-1">:</td>
                                            <td class="px-2 pt-1 pb-1"><span
                                                    class="text-dark">{{$order->customer !=null? $order->customer['email']: translate('Not found')}}</span>
                                            </td>
                                        </tr>
                                        <tr>
                                            <td class="px-2 pt-1 pb-1">{{ translate('Phone') }}</td>
                                            <td class="pt-1 pb-1">:</td>
                                            <td class="px-2 pt-1 pb-1"><span
                                                    class="text-dark">{{$order->customer !=null? $order->customer['phone']: translate('Not found')}}</span>
                                            </td>
                                        </tr>
                                    @endif
                                @endif
                                </tbody>
                            </table>
                        </td>
                    </tr>
                    </tbody>
                </table>
            </td>
        </tr>
        </tbody>
    </table>
    <div class="border rounded">
        <table class="table">
            <thead>
            <tr>
                <th class="p-2 text-left">{{ translate('Item Description') }}</th>
                <th class="p-2 text-center">{{ translate('Quantity') }}</th>
                <th class="p-2 text-right">{{ translate('Unit Price') }}</th>
                <th class="p-2 text-right">{{ translate('Total') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach($order->details as $key=>$details)
                <tr>
                    <td class="px-2 pt-1 pb-1">
                        <h6 class="m-0">{{ $productNames[$details->id] }}</h6>
                        @if($details['variant'])
                            <p class="m-0">{{ translate('Variation')}} : {{$details['variant']}}</p>
                        @endif
                    </td>
                    <td class="px-2 pt-1 pb-1 text-center">{{$details->qty}}</td>
                    <td class="px-2 pt-1 pb-1 text-right">{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $details['price']), currencyCode: getCurrencyCode()) }}</td>
                    <td class="px-2 pt-1 pb-1 text-right">{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $details['price'] * $details['qty']), currencyCode: getCurrencyCode()) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <table class="table">
            <tbody>
            <tr>
                <td colspan="4" class="p-2"></td>
            </tr>
            <tr>
                <td colspan="4" class="border-dashed-top p-2"></td>
            </tr>
            <tr>
                <td colspan="4">
                    <table class="table">
                        <tbody>
                        <tr>
                            <td class="text-right">
                                <table class="ml-auto">
                                    <tbody>
                                    @if($order['edited_status'] == 1)
                                        <tr>
                                            <td colspan="2" class="note text-left mb-3">#{{ translate('Note') }}
                                                : {{ translate('Total bill has been updated after the edits') }}.
                                            </td>
                                        </tr>
                                    @endif
                                    @if($order['payment_method'] == 'cash_on_delivery' && $order['bring_change_amount'] > 0)
                                        <tr>
                                            <td colspan="2" class="note text-left mb-3">
                                                <span>* {{ translate('Please ensure the deliveryman has') }} </span>
                                                <span
                                                    class="fw-semibold">{{ $order['bring_change_amount'] }} {{ $order['bring_change_amount_currency'] ?? '' }}</span>
                                                <span> {{ translate('In change ready for the customer') }}</span>
                                            </td>
                                        </tr>
                                    @endif
                                    <tr>
                                        <td class="px-2 pt-1 pb-1 text-left">{{ translate('Total Item Price') }}</td>
                                        <td class="px-2 pt-1 pb-1 text-right">
                                            <span
                                                class="text-dark">{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $orderTotalPriceSummary['itemPrice']), currencyCode: getCurrencyCode()) }}</span>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="px-2 pt-1 pb-1 text-left">{{ translate('Item Discount') }}</td>
                                        <td class="px-2 pt-1 pb-1 text-right">
                                            <span
                                                class="text-dark">-{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $orderTotalPriceSummary['itemDiscount']), currencyCode: getCurrencyCode()) }}</span>
                                        </td>
                                    </tr>
                                    @if ($order->order_type != 'default_type')
                                        <tr>
                                            <td class="px-2 pt-1 pb-1 text-left">{{ translate('Extra discount') }}</td>
                                            <td class="px-2 pt-1 pb-1 text-right">
                                                <span
                                                    class="text-dark">-{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $orderTotalPriceSummary['extraDiscount']), currencyCode: getCurrencyCode()) }}</span>
                                            </td>
                                        </tr>
                                    @endif
                                    <tr>
                                        <td class="px-2 pt-1 pb-1 text-left">{{ translate('Subtotal') }}</td>
                                        <td class="px-2 pt-1 pb-1 text-right">
                                            <span
                                                class="text-dark">{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $orderTotalPriceSummary['subTotal']), currencyCode: getCurrencyCode()) }}</span>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="px-2 pt-1 pb-1 text-left">{{ translate('Coupon Discount') }}</td>
                                        <td class="px-2 pt-1 pb-1 text-right">
                                            <span
                                                class="text-dark">-{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $orderTotalPriceSummary['couponDiscount']), currencyCode: getCurrencyCode()) }}</span>
                                        </td>
                                    </tr>
                                    @if($orderTotalPriceSummary['referAndEarnDiscount'] > 0)
                                        <tr>
                                            <td class="px-2 pt-1 pb-1 text-left">{{ translate('Referral Discount') }}</td>
                                            <td class="px-2 pt-1 pb-1 text-right">
                                                <span
                                                    class="text-dark">-{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $orderTotalPriceSummary['referAndEarnDiscount']), currencyCode: getCurrencyCode()) }}</span>
                                            </td>
                                        </tr>
                                    @endif
                                    <tr>
                                        <td class="px-2 pt-1 pb-1 text-left">{{ translate('Tax fee') }}</td>
                                        <td class="px-2 pt-1 pb-1 text-right">
                                            <span
                                                class="text-dark">{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $orderTotalPriceSummary['itemTaxTotal']), currencyCode: getCurrencyCode()) }}</span>
                                        </td>
                                    </tr>
                                    @if ($orderTotalPriceSummary['deliveryChargeTaxTotal'] > 0)
                                        <tr>
                                            <td class="px-2 pt-1 pb-1 text-left">{{ translate('Tax on delivery charge') }}</td>
                                            <td class="px-2 pt-1 pb-1 text-right">
                                                <span
                                                    class="text-dark">{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $orderTotalPriceSummary['deliveryChargeTaxTotal']), currencyCode: getCurrencyCode()) }}</span>
                                            </td>
                                        </tr>
                                    @endif
                                    @if($order->order_type == 'default_type' && $order?->is_shipping_free != 1)
                                        <tr>
                                            <td class="px-2 pt-1 pb-1 text-left">{{ translate('Shipping fee') }}</td>
                                            <td class="px-2 pt-1 pb-1 text-right">
                                                <span
                                                    class="text-dark">{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $orderTotalPriceSummary['shippingTotal']), currencyCode: getCurrencyCode()) }}</span>
                                            </td>
                                        </tr>
                                    @endif
                                    <tr>
                                        <td colspan="2" class="border-bottom px-2 pb-2"></td>
                                    </tr>
                                    <tr>
                                        <td colspan="2" class="text-right">
                                            <table class="ml-auto w-100">
                                                <tbody>
                                                <tr>
                                                    <td class="px-2 pt-1 pb-1 text-left">
                                                        <h5 class="m-0">{{ translate('Total') }}
                                                            <span class="fs-10 fw-medium">
                                                                    {{ $orderTotalPriceSummary['tax_model'] == 'include' ? '('.translate('Tax : Inc.').')' : '' }}
                                                                </span>
                                                        </h5>
                                                    </td>
                                                    <td class="px-2 pt-1 pb-1 text-right">
                                                        <h5 class="m-0">{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $orderTotalPriceSummary['totalAmount']), currencyCode: getCurrencyCode()) }}</h5>
                                                    </td>
                                                </tr>
                                                @if ($order->order_type == 'POS' || $order->order_type == 'pos')
                                                    <tr>
                                                        <td class="px-2 pt-1 pb-1 text-left">
                                                            <p class="m-0 text-dark">{{ translate('Paid Amount') }}</p>
                                                        </td>
                                                        <td class="px-2 pt-1 pb-1 text-right">
                                                            <p class="m-0 text-dark">{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $orderTotalPriceSummary['paidAmount']), currencyCode: getCurrencyCode()) }}</p>
                                                        </td>
                                                    </tr>
                                                @endif
                                                @if($order['edited_status'] == 1 && $order?->latestEditHistory)

                                                    @if($order?->latestEditHistory?->order_due_amount > 0)
                                                        @if($order?->latestEditHistory?->order_due_payment_status == 'paid')
                                                            <tr>
                                                                <td class="px-2 pt-1 pb-1 text-left">
                                                                    <h5 class="m-0">
                                                                        {{ translate('Paid Amount') }}
                                                                    </h5>
                                                                </td>
                                                                <td class="px-2 pt-1 pb-1 text-right">
                                                                    <h5 class="m-0">
                                                                        {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $order?->latestEditHistory?->order_amount
                                                                                - $order?->latestEditHistory?->order_due_amount), currencyCode: getCurrencyCode()) }}
                                                                    </h5>
                                                                </td>
                                                            </tr>
                                                            <tr>
                                                                <td class="px-2 pt-1 pb-1 text-left">
                                                                    <h5 class="m-0">
                                                                        {{ translate('Due Amount Paid By') }}
                                                                        <span>
                                                                        ({{ ucwords(str_replace('_',' ',$order?->latestEditHistory?->order_due_payment_method)) }})
                                                                    </span>
                                                                    </h5>
                                                                </td>
                                                                <td class="px-2 pt-1 pb-1 text-right">
                                                                    <h5 class="m-0">
                                                                        {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $order?->latestEditHistory?->order_due_amount), currencyCode: getCurrencyCode()) }}
                                                                    </h5>
                                                                </td>
                                                            </tr>

                                                            <tr>
                                                                <td class="px-2 pt-1 pb-1 text-left">
                                                                    <h5 class="m-0">
                                                                        {{ translate('Total Paid Amount') }}
                                                                    </h5>
                                                                </td>
                                                                <td class="px-2 pt-1 pb-1 text-right">
                                                                    <h5 class="m-0">
                                                                        {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $order?->latestEditHistory?->order_amount), currencyCode: getCurrencyCode()) }}
                                                                    </h5>
                                                                </td>
                                                            </tr>
                                                        @else
                                                            <tr>
                                                                <td class="px-2 pt-1 pb-1 text-left">
                                                                    <h5 class="m-0">
                                                                        {{ translate('Due Amount') }}
                                                                        <span class="text-danger">
                                                                        ({{ translate($order?->latestEditHistory?->order_due_payment_status) }})
                                                                    </span>
                                                                    </h5>
                                                                </td>
                                                                <td class="px-2 pt-1 pb-1 text-right">
                                                                    <h5 class="m-0">
                                                                        {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $order?->latestEditHistory?->order_due_amount), currencyCode: getCurrencyCode()) }}
                                                                    </h5>
                                                                </td>
                                                            </tr>
                                                        @endif
                                                    @endif


                                                    @if($order?->latestEditHistory?->order_return_amount > 0)
                                                        @if($order?->latestEditHistory?->order_return_payment_status == 'returned')
                                                            <tr>
                                                                <td class="px-2 pt-1 pb-1 text-left">
                                                                    <h5 class="m-0">
                                                                        {{ translate('Paid Amount') }}
                                                                    </h5>
                                                                </td>
                                                                <td class="px-2 pt-1 pb-1 text-right">
                                                                    <h5 class="m-0">
                                                                        {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $order?->latestEditHistory?->order_amount
                                                                                + $order?->latestEditHistory?->order_return_amount), currencyCode: getCurrencyCode()) }}
                                                                    </h5>
                                                                </td>
                                                            </tr>

                                                            <tr>
                                                                <td class="px-2 pt-1 pb-1 text-left">
                                                                    <h5 class="m-0">
                                                                        {{ translate('Returned By') }}
                                                                        <span>
                                                                        ({{ ucwords(str_replace('_',' ',$order?->latestEditHistory?->order_return_payment_method)) }})
                                                                    </span>
                                                                    </h5>
                                                                </td>
                                                                <td class="px-2 pt-1 pb-1 text-right">
                                                                    <h5 class="m-0">
                                                                        {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $order?->latestEditHistory?->order_return_amount), currencyCode: getCurrencyCode()) }}
                                                                    </h5>
                                                                </td>
                                                            </tr>
                                                        @else
                                                            <tr>
                                                                <td class="px-2 pt-1 pb-1 text-left">
                                                                    <h5 class="m-0">
                                                                        {{ translate('Amount To Return') }}
                                                                        <span class="text-danger">
                                                                        ({{ translate($order?->latestEditHistory?->order_return_payment_status) }})
                                                                    </span>
                                                                    </h5>
                                                                </td>
                                                                <td class="px-2 pt-1 pb-1 text-right">
                                                                    <h5 class="m-0">
                                                                        {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $order?->latestEditHistory?->order_return_amount), currencyCode: getCurrencyCode()) }}
                                                                    </h5>
                                                                </td>
                                                            </tr>
                                                        @endif
                                                    @endif
                                                @endif

                                                @if ($order->order_type == 'POS' || $order->order_type == 'pos')
                                                    <tr>
                                                        <td class="px-2 pt-1 pb-1 text-left">
                                                            <h5 class="m-0">{{ translate('Change Amount') }}</h5>
                                                        </td>
                                                        <td class="px-2 pt-1 pb-1 text-right">
                                                            <h5 class="m-0">{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $orderTotalPriceSummary['changeAmount']), currencyCode: getCurrencyCode()) }}</h5>
                                                        </td>
                                                    </tr>
                                                @endif
                                                </tbody>
                                            </table>
                                        </td>
                                    </tr>
                                    </tbody>
                                </table>
                            </td>
                        </tr>
                        </tbody>
                    </table>
                </td>
            </tr>
            </tbody>
        </table>
    </div>
    <div class="invoice-end-note">
        <table class="table mt-3">
            <tbody>
            <tr>
                <td class="border-dashed-top p-2"></td>
            </tr>
            <tr>
                <td class="text-center">
                    <h5 class="fw-normal m-0">{{ translate('Thanks for the purchase') }}</h5>
                </td>
            </tr>
            @if(isset($invoiceSettings['terms_and_condition']))
                <tr>
                    <td colspan="2" class="p-2"></td>
                </tr>
                <tr>
                    <td class="border-dashed-top p-2"></td>
                </tr>
                <tr>
                    <td class="px-2 pt-2">
                        <h5 class="m-0">{{ translate('Terms & Conditions') }}</h5>
                        <p class="m-0">{{$invoiceSettings['terms_and_condition']}}</p>
                    </td>
                </tr>
            @endif
            </tbody>
        </table>
    </div>
</div>
</body>
</html>
