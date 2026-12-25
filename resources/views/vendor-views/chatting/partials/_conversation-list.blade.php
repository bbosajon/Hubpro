@foreach($conversations as $conversation)
    @include('vendor-views.chatting.partials._conversation-row', ['conversation' => $conversation])
@endforeach
