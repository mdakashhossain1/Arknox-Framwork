<x-arknox-exceptions-renderer::layout>
    <x-arknox-exceptions-renderer::section-container class="px-6 py-0 sm:py-0">
        <x-arknox-exceptions-renderer::topbar :title="$exception->title()" :markdown="$exceptionAsMarkdown" />
    </x-arknox-exceptions-renderer::section-container>

    <x-arknox-exceptions-renderer::separator />

    <x-arknox-exceptions-renderer::section-container class="flex flex-col gap-8 py-0 sm:py-0">
        <x-arknox-exceptions-renderer::header :$exception />
    </x-arknox-exceptions-renderer::section-container>

    <x-arknox-exceptions-renderer::separator class="-mt-5 -z-10" />

    <x-arknox-exceptions-renderer::section-container class="flex flex-col gap-8 pt-14">
        <x-arknox-exceptions-renderer::trace :$exception />

        <x-arknox-exceptions-renderer::query :queries="$exception->applicationQueries()" />
    </x-arknox-exceptions-renderer::section-container>

    <x-arknox-exceptions-renderer::separator />

    <x-arknox-exceptions-renderer::section-container class="flex flex-col gap-12">
        <x-arknox-exceptions-renderer::request-header :headers="$exception->requestHeaders()" />

        <x-arknox-exceptions-renderer::request-body :body="$exception->requestBody()" />

        <x-arknox-exceptions-renderer::routing :routing="$exception->applicationRouteContext()" />

        <x-arknox-exceptions-renderer::routing-parameter :routeParameters="$exception->applicationRouteParametersContext()" />
    </x-arknox-exceptions-renderer::section-container>

    <x-arknox-exceptions-renderer::separator />

    @if (! app()->runningUnitTests() && ! app()->runningInConsole())
        <x-arknox-exceptions-renderer::section-container class="pb-0 sm:pb-0">
            <x-arknox-exceptions-renderer::arknox-ascii-spotlight />
        </x-arknox-exceptions-renderer::section-container>
    @endif
</x-arknox-exceptions-renderer::layout>
