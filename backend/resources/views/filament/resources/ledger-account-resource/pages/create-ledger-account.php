@extends('filament.layouts.app')

@section('content')
<div class="flex flex-col h-full">
    <div class="border-b border-gray-800 flex items-center justify-between">
        <h2 class="font-semibold text-lg">Create Ledger Account</h2>
    </div>

    <div class="flex-1 overflow-auto">
        {{ $form->render() }}
    </div>
</div>
@endsection