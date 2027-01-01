@php
    use Capell\Admin\Support\Publishing\SavingMoment;

    $draft = $this->draft;
    $version = $draft === null ? '' : "{$draft->id}, '{$draft->revision}', '{$draft->content_hash}'";
@endphp

<div>
    @if ($draft)
        <x-capell-admin::unsaved-work
            :time="SavingMoment::say($draft->saved_at, $this->zone())"
            :since="$this->savedSince"
            :continue="'restore(' . $version . ')'"
            :discard="'discard(' . $version . ')'"
        />
    @endif
</div>
