@if ($notice['work'])
    <x-capell-admin::unsaved-work
        :time="$notice['time']"
        :since="$notice['since']"
        :continue="'continueTypedWork(' . $notice['work']->id . ', \'' . $notice['work']->revision . '\')'"
        :discard="'discardTypedWork(' . $notice['work']->id . ', \'' . $notice['work']->revision . '\')'"
    />
@endif
