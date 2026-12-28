@props(['quiet' => false])
<button {{ $attributes->merge(['type' => 'submit', 'class' => 'px-4 py-2 text-sm rounded '.($quiet ? 'border border-gray-300 text-gray-700' : 'bg-indigo-600 text-white hover:bg-indigo-700')]) }}>{{ $slot }}</button>
