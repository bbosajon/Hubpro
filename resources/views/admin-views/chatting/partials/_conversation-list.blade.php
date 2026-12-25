@foreach($conversations as $conversation)
    @include('admin-views.chatting.partials._conversation-row', ['conversation' => $conversation])
@endforeach
