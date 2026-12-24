<?php

declare(strict_types=1);

namespace Capell\Core\Support\Bootstrap;

use Capell\Core\Events\PageSaved;
use Capell\Core\EventSourcing\Aggregates\PageAggregate;
use Capell\Core\EventSourcing\Listeners\RecordPageRevision;
use Capell\Core\EventSourcing\Models\Snapshot;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\EventSourcing\Projectors\PageProjector;
use Capell\Core\EventSourcing\Reactors\PageWorkflowReactor;
use Capell\Core\EventSourcing\Rollback\RollbackValidatorRegistry;
use Capell\Core\EventSourcing\Rollback\Support\StateDiffer;
use Capell\Core\EventSourcing\Rollback\Validators\PageReferentialIntegrityRollbackValidator;
use Capell\Core\EventSourcing\Rollback\Validators\PageUrlUniquenessRollbackValidator;
use Capell\Core\EventSourcing\Serializers\PageStateSerializer;
use Capell\Core\EventSourcing\Support\EventSourcedRegistry;
use Capell\Core\EventSourcing\Support\PageRevisionBatch;
use Capell\Core\EventSourcing\Support\PageVersionContext;
use Capell\Core\Models\Page;
use Capell\Core\Support\PageDrafts\PageDraftParts;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use ReflectionClass;
use Spatie\EventSourcing\EventSourcingServiceProvider;
use Spatie\EventSourcing\Snapshots\EloquentSnapshot;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;

final readonly class EventSourcingBootstrapper
{
    public function __construct(
        private Application $app,
        private Repository $config,
        private Dispatcher $events,
    ) {}

    public function register(): void
    {
        $this->app->singleton(EventSourcedRegistry::class);
        $this->app->singleton(RollbackValidatorRegistry::class);
        $this->app->singleton(StateDiffer::class);
        $this->app->scoped(PageVersionContext::class);
        $this->app->scoped(PageRevisionBatch::class);
        $this->app->scoped(PageDraftParts::class);

        if (! $this->app instanceof CachesConfiguration || ! $this->app->configurationIsCached()) {
            $providerFile = new ReflectionClass(EventSourcingServiceProvider::class)->getFileName();

            if ($providerFile !== false) {
                $defaults = require dirname($providerFile, 2) . '/config/event-sourcing.php';
                $this->config->set('event-sourcing', array_merge($defaults, $this->config->get('event-sourcing', [])));
            }
        }

        if ($this->config->get('event-sourcing.stored_event_model') === EloquentStoredEvent::class) {
            $this->config->set('event-sourcing.stored_event_model', StoredEvent::class);
        }

        if ($this->config->get('event-sourcing.snapshot_model') === EloquentSnapshot::class) {
            $this->config->set('event-sourcing.snapshot_model', Snapshot::class);
        }

        $this->config->set([
            'event-sourcing.projectors' => array_values(array_unique([
                ...(array) $this->config->get('event-sourcing.projectors', []),
                PageProjector::class,
            ])),
            'event-sourcing.reactors' => array_values(array_unique([
                ...(array) $this->config->get('event-sourcing.reactors', []),
                PageWorkflowReactor::class,
            ])),
            'event-sourcing.auto_discover_projectors_and_reactors' => [],
            'event-sourcing.aggregate_event_order_column' => 'aggregate_version',
        ]);

        $this->app->make(EventSourcedRegistry::class)->register(
            Page::class,
            PageAggregate::class,
            PageStateSerializer::class,
        );

        $validators = $this->app->make(RollbackValidatorRegistry::class);
        $validators->register(Page::class, PageUrlUniquenessRollbackValidator::class);
        $validators->register(Page::class, PageReferentialIntegrityRollbackValidator::class);
    }

    public function boot(): void
    {
        $this->events->listen(PageSaved::class, [RecordPageRevision::class, 'handle']);
    }
}
