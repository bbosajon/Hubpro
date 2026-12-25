@extends('payment.layouts.master')

@section('content')

    @if(isset($config))
        <div>
            <h1 class="text-center my-3">{{ "Please do not refresh this page..." }}</h1>
        </div>

        <div class="row justify-content-center">
            <div class="col-md-6 mb-4">
                <div class="card">
                    <div class="card-body" style="height: 70px">
                        <form id="form" method="post" action="https://{{ ($config->mode ?? 'test') == 'live' ? 'app.senangpay.my' : 'sandbox.senangpay.my' }}/payment/{{ $config->merchant_id }}">
                            <input type="hidden" name="amount" value="{{ $amount }}">
                            <input type="hidden" name="name" value="{{ $payer->name ?? '' }}">
                            <input type="hidden" name="email" value="{{ $payer->email ?? '' }}">
                            <input type="hidden" name="phone" value="{{ $payer->phone ?? '' }}">
                            <input type="hidden" name="hash" value="{{ $hash }}">
                            <input type="hidden" name="detail" value="{{ $detail }}">
                            <input type="hidden" name="order_id" value="{{ $orderId }}">
                        </form>

                    </div>
                </div>
            </div>
        </div>

    @endif

    <script type="text/javascript">
        document.addEventListener("DOMContentLoaded", function () {
            const senangPayForm = document.getElementById("form");
            senangPayForm.submit();
        });
    </script>

@endsection
