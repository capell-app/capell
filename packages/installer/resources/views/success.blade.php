@extends('capell-installer::layouts.installer')

@section('title', __('capell-installer::installer.launchpad_heading'))
@section('bodyClass', 'installer-screen-success')

@section('content')
    <main
        class="panel"
        role="main"
    >
        <header class="panel-header">
            <h1 id="panel-heading">
                {{ __('capell-installer::installer.page_title') }}
            </h1>
            <div
                class="brand-logo"
                aria-label="Capell"
                role="img"
            >
                @if (view()->exists('capell-admin::img.logo'))
                    @include('capell-admin::img.logo')
                @else
                    <span>Capell</span>
                @endif
            </div>
        </header>

        <div class="panel-body completion-panel">
            <section class="section completion-security-panel">
                <div class="completion-security-copy">
                    <h2>
                        {{ __('capell-installer::installer.remove_installer_recommendation_heading') }}
                    </h2>
                    <p>{{ __('capell-installer::installer.remove_installer_recommendation_body') }}</p>
                </div>

                @php
                    $installerRemovalRuns = ($canRemoveInstaller ?? false) && config('capell.server_side_tooling', false) === true;
                @endphp

                @if ($installerRemovalRuns)
                    <form
                        method="POST"
                        action="{{ route('capell-installer.destroy') }}"
                        data-remove-installer-form
                        onsubmit="
                            return confirm(
                                @js(__('capell-installer::installer.remove_installer_confirm')),
                            )
                        "
                    >
                        @csrf
                        <button
                            class="button primary"
                            type="submit"
                        >
                            {{ __('capell-installer::installer.remove_installer') }}
                        </button>
                    </form>
                @else
                    <p data-installer-removal-command>
                        {{ __('capell-installer::installer.remove_installer_command_intro') }}
                        <code>composer remove capell-app/installer</code>
                    </p>
                @endif
            </section>

            @if ($showWelcomeRouteChoice ?? false)
                <section class="section">
                    <p>{{ __('capell-installer::installer.welcome_route_help') }}</p>
                    <form
                        method="POST"
                        action="{{ route('capell-installer.remove-welcome-route', ['installId' => $installId]) }}"
                    >
                        @csrf
                        <button
                            type="submit"
                            class="button secondary"
                        >
                            {{ __('capell-installer::installer.welcome_route_remove') }}
                        </button>
                    </form>
                </section>
            @endif
            @if ($welcomeRouteError ?? false)
                <p role="alert">{{ __('capell-installer::installer.welcome_route_failure') }}</p>
            @endif
            @if ($welcomeRouteRemoved ?? false)
                <p>{{ __('capell-installer::installer.welcome_route_removed') }}</p>
            @endif

            <section class="section completion-success-panel">
                <div class="completion-primary-column">
                    <span class="launchpad-success-badge">
                        {{ __('capell-installer::installer.status_complete') }}
                    </span>

                    <div class="completion-copy">
                        <h2>
                            {{ __('capell-installer::installer.launchpad_heading') }}
                        </h2>
                    </div>

                    @if ($primaryAdmin !== null)
                        <div class="launchpad-account-summary">
                            <strong>
                                {{ __('capell-installer::installer.launchpad_primary_admin') }}
                            </strong>
                            <span>{{ $primaryAdmin }}</span>
                        </div>
                    @else
                        <p class="completion-security-note">
                            {{ __('capell-installer::installer.launchpad_details_hidden') }}
                        </p>
                    @endif
                </div>

                <div class="completion-launch-column">
                    @if ($completion->adminUrl !== null)
                        <div class="completion-checklist">
                            <h3>
                                {{ __('capell-installer::installer.launchpad_checklist_title') }}
                            </h3>
                            <p>
                                @if ($existingAccount)
                                    {{ __('capell-installer::installer.launchpad_message_existing_account') }}
                                @else
                                    {{ __('capell-installer::installer.launchpad_message') }}
                                @endif
                            </p>

                            <ul>
                                @forelse ($handoffTips as $tip)
                                    <li data-handoff-tip="{{ $tip['key'] }}">
                                        <strong>{{ $tip['label'] }}:</strong>
                                        {{ $tip['detail'] }}
                                    </li>
                                @empty
                                    <li>
                                        {{ __('capell-installer::installer.launchpad_check_pages') }}
                                    </li>
                                @endforelse
                                <li>
                                    <a
                                        href="{{ $firstPageGuideUrl }}"
                                        rel="noopener noreferrer"
                                        target="_blank"
                                        >{{ __('capell-installer::installer.launchpad_first_page_guide') }}</a
                                    >
                                </li>
                                <li>
                                    {{ __('capell-installer::installer.launchpad_check_site_settings') }}
                                </li>

                                @if ($roleUsersCreated)
                                    <li>
                                        {{ __('capell-installer::installer.launchpad_check_roles') }}
                                    </li>
                                @endif
                            </ul>
                        </div>
                    @endif

                    <div class="completion-actions">
                        <a
                            class="button secondary"
                            href="{{ $completion->destination() }}"
                        >
                            @if ($completion->adminUrl !== null) {{ __('capell-installer::installer.go_to_admin') }}@else {{ __('capell-installer::installer.return_to_site') }}@endif
                        </a>
                        @if ($completion->adminUrl !== null)
                            <a
                                class="button secondary"
                                href="{{ $completion->siteUrl }}"
                            >
                                {{ __('capell-installer::installer.return_to_site') }}
                            </a>
                        @endif
                    </div>
                </div>
            </section>
        </div>
    </main>
@endsection
