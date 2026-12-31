<?php

declare(strict_types=1);

namespace SuperKernel\Aop\Tests\Integration;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use ReflectionClass;
use ReflectionException;
use stdClass;
use SuperKernel;
use SuperKernel\Annotator\AnnotationCollector;
use SuperKernel\Annotator\Model\AttributeMetadata;
use SuperKernel\Annotator\Model\PackageAnnotations;
use SuperKernel\Aop\Attribute\Aspect;
use SuperKernel\Aop\AutoLoader;
use SuperKernel\Aop\Collector\AspectCollector;
use SuperKernel\Aop\Listener\BeforeApplicationStartListener;
use SuperKernel\Aop\Mutation\Mutator;
use SuperKernel\Aop\Runtime\SourceMetadata;
use SuperKernel\Aop\Tests\Fixture\FollowingStartupListener;
use SuperKernel\Aop\Tests\Fixture\PeerStartupListener;
use SuperKernel\Aop\Tests\Fixture\RecordingAspect;
use SuperKernel\Aop\Tests\Fixture\SelectedService;
use SuperKernel\Aop\Tests\Fixture\UnmarkedService;
use SuperKernel\Attribute\Listener;
use SuperKernel\Contract\AnnotationCollectorInterface;
use SuperKernel\Contract\ApplicationInterface;
use SuperKernel\Contract\AutoLoaderInterface;
use SuperKernel\Contract\ListenerInterface;
use SuperKernel\Contract\PackageManagerInterface;
use SuperKernel\Contract\VendorDirInterface;
use SuperKernel\Di\Container;
use SuperKernel\Event\BeforeApplicationStart;
use SuperKernel\EventDispatcher\EventDispatcher;
use SuperKernel\Mimic\Driver\FileDriver;
use SuperKernel\Mimic\Driver\StreamDriver;
use SuperKernel\Mimic\MimicFactory;
use SuperKernel\Testing\TestContainer;
use TypeError;

use function array_slice;
use function array_values;
use function class_exists;
use function iterator_to_array;
use function spl_autoload_functions;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function sys_get_temp_dir;

use const PHP_INT_MAX;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class StartupListenerTest extends TestCase
{
    /**
     * @throws ReflectionException         when a declaration cannot be collected
     * @throws ContainerExceptionInterface when a test listener cannot be resolved
     */
    public function testDiscoveredStartupListenerRunsInTheHighestPriorityGroup(): void
    {
        $listener = $this->emptyListener();
        $following = new FollowingStartupListener();
        $provider = $this->provider($listener, $following);
        $application = $this->createStub(ApplicationInterface::class);
        $event = new BeforeApplicationStart($application);
        $callbacks = iterator_to_array($provider->getListenersForEvent($event), false);

        $this->assertCount(2, $callbacks);
        $this->assertSame($listener, $callbacks[0][0]);
        $this->assertSame($following, $callbacks[1][0]);

        $dispatcher = new EventDispatcher($provider);
        $this->assertSame($event, $dispatcher->dispatch($event));
        $this->assertSame($event, $dispatcher->dispatch($event));
        $this->assertSame($application, $event->application());
        $this->assertSame([
            $event,
            $event,
        ], $following->events);
        $this->assertSame([], iterator_to_array($provider->getListenersForEvent(new stdClass()), false));
    }

    /**
     * @throws ReflectionException         when a declaration cannot be collected
     * @throws ContainerExceptionInterface when a test listener cannot be resolved
     */
    public function testEqualMaximumPrioritiesPreserveDiscoveryOrder(): void
    {
        $listener = $this->emptyListener();
        $peer = new PeerStartupListener();
        $provider = $this->provider($listener, $peer, true);
        $event = new BeforeApplicationStart($this->createStub(ApplicationInterface::class));
        $callbacks = iterator_to_array($provider->getListenersForEvent($event), false);

        $this->assertSame($peer, $callbacks[0][0]);
        $this->assertSame($listener, $callbacks[1][0]);
    }

    /** @throws ContainerExceptionInterface When an unexpected service lookup occurs */
    public function testEmptyCollectorLeavesTheSplStackUntouched(): void
    {
        $before = spl_autoload_functions();
        $listener = $this->emptyListener();

        $listener->process(new BeforeApplicationStart($this->createStub(ApplicationInterface::class)));

        $this->assertSame($before, spl_autoload_functions());
    }

    /** @throws ContainerExceptionInterface When the aspect loader cannot be resolved */
    public function testNonEmptyCollectorDefersLoaderCreationUntilStartupAndRegistersItOnce(): void
    {
        $aspects = $this->aspects([
            'Acme\\CollectedAspect',
        ]);
        $shared = $this->createStub(AutoLoaderInterface::class);
        $vendor = $this->createStub(VendorDirInterface::class);
        $vendor->method('__toString')->willReturn(sys_get_temp_dir());
        $loader = null;
        $packages = $this->createMock(PackageManagerInterface::class);
        $packages->expects($this->never())->method('allClasses');
        $sources = new SourceMetadata($packages);
        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->exactly(2))->method('get')->with(AutoLoader::class)->willReturnCallback(
            static function () use ($aspects, $shared, $vendor, $container, $packages, $sources, &$loader): AutoLoader {
                $mutator = new Mutator($sources);

                return $loader ??= new AutoLoader($aspects, $shared, new MimicFactory(
                    new FileDriver($vendor, $mutator, $packages),
                    new StreamDriver($mutator),
                ), $container, $sources);
            },
        );
        $before = spl_autoload_functions();
        $listener = new BeforeApplicationStartListener($aspects, $container);
        $event = new BeforeApplicationStart($this->createStub(ApplicationInterface::class));
        $this->assertNull($loader);
        $this->assertSame($before, spl_autoload_functions());

        try {
            $listener->process($event);
            $listener->process($event);

            $this->assertInstanceOf(AutoLoader::class, $loader);
            $this->assertSame($loader, spl_autoload_functions()[0]);
            $this->assertSame($before, array_slice(spl_autoload_functions(), 1));
        } finally {
            foreach (spl_autoload_functions() as $registered) {
                spl_autoload_unregister($registered);
            }

            foreach ($before as $registered) {
                spl_autoload_register($registered);
            }
        }
    }

    /** @throws ContainerExceptionInterface When the aspect loader cannot be resolved */
    public function testStartupDoesNotResolveOrValidateConfiguredAdvice(): void
    {
        $collector = $this->createStub(AnnotationCollectorInterface::class);
        $collector->method('getClassesWithAttribute')->willReturn([
            SuperKernel\Aop\Tests\Fixture\RecordingAspect::class => [
                new SuperKernel\Annotator\Model\AttributeMetadata(new SuperKernel\Aop\Attribute\Aspect(
                    methods: [
                        SuperKernel\Aop\Tests\Fixture\SelectedService::class => [
                            'value',
                        ],
                    ],
                    propertyHooks: [
                        SuperKernel\Aop\Tests\Fixture\UnmarkedService::class => [
                            'value' => [
                                'get',
                            ],
                        ],
                    ],
                )),
            ],
        ]);
        $aspects = new AspectCollector($collector);
        $vendor = $this->createStub(VendorDirInterface::class);
        $vendor->method('__toString')->willReturn(sys_get_temp_dir());
        $shared = $this->createMock(AutoLoaderInterface::class);
        $shared->expects($this->never())->method('getClassMap');
        $container = $this->createMock(ContainerInterface::class);
        $packages = $this->createMock(PackageManagerInterface::class);
        $packages->expects($this->never())->method('allClasses');
        $sources = new SourceMetadata($packages);
        $mutator = new Mutator($sources);
        $loader = new AutoLoader(
            $aspects,
            $shared,
            new MimicFactory(new FileDriver($vendor, $mutator, $packages), new StreamDriver($mutator)),
            $container,
            $sources,
        );
        $container->expects($this->exactly(2))->method('get')->with(AutoLoader::class)->willReturn($loader);
        $listener = new BeforeApplicationStartListener($aspects, $container);
        $event = new BeforeApplicationStart($this->createStub(ApplicationInterface::class));

        try {
            $listener->process($event);
            $listener->process($event);

            $this->assertSame($loader, spl_autoload_functions()[0]);
            $this->assertFalse(class_exists(RecordingAspect::class, false));
            $this->assertFalse(class_exists(SelectedService::class, false));
            $this->assertFalse(class_exists(UnmarkedService::class, false));
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    /** @throws ContainerExceptionInterface When the aspect loader cannot be resolved */
    public function testWrongPsrLoaderFailsAtTheTypedActivationBoundary(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->expects(self::once())->method('get')->with(AutoLoader::class)->willReturn(new stdClass());
        $listener = new BeforeApplicationStartListener($this->aspects([
            'Acme\\CollectedAspect',
        ]), $container);

        $this->expectException(TypeError::class);
        $this->expectExceptionMessageIsOrContains('AutoLoaderResolution::resolve()');

        $listener->process(new BeforeApplicationStart($this->createStub(ApplicationInterface::class)));
    }

    private function emptyListener(): BeforeApplicationStartListener
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->never())->method('get');

        return new BeforeApplicationStartListener($this->aspects(), $container);
    }

    /** @param list<class-string> $classes */
    private function aspects(array $classes = []): AspectCollector
    {
        $metadata = [];

        foreach ($classes as $class) {
            $metadata[$class] = [
                new AttributeMetadata(new Aspect()),
            ];
        }

        $collector = $this->createStub(AnnotationCollectorInterface::class);
        $collector->method('getClassesWithAttribute')->willReturn($metadata);

        return new AspectCollector($collector);
    }

    /**
     * @throws ReflectionException         when a declaration cannot be collected
     * @throws ContainerExceptionInterface when the listener provider cannot be created
     */
    private function provider(
        BeforeApplicationStartListener $listener,
        ListenerInterface              $peer,
        bool                           $peerPackageFirst = false,
    ): ListenerProviderInterface
    {
        $attributes = new ReflectionClass($listener)->getAttributes(Listener::class);
        $this->assertCount(1, $attributes);
        $this->assertSame(PHP_INT_MAX, $attributes[0]->newInstance()->priority);
        $classes = [
            SuperKernel\EventDispatcher\Provider\ListenerProviderProvider::class,
            SuperKernel\Aop\Listener\BeforeApplicationStartListener::class,
        ];
        $entries = [
            BeforeApplicationStartListener::class => $listener,
            $peer::class                          => $peer,
        ];

        if ($peerPackageFirst) {
            // The two records stand for a build in which the peer's package comes before aop's.
            $container = new Container(new AnnotationCollector([
                self::record('test/peer', [
                    $peer::class,
                ]),
                self::record('test/aop', $classes),
            ]), $entries);
        } else {
            $container = TestContainer::create([
                ...$classes,
                $peer::class,
            ], $entries);
        }

        $provider = $container->get(ListenerProviderInterface::class);
        $this->assertInstanceOf(ListenerProviderInterface::class, $provider);

        return $provider;
    }

    /**
     * @param non-empty-string   $package
     * @param list<class-string> $classes
     *
     * @throws ReflectionException when a declaration cannot be collected
     */
    private static function record(string $package, array $classes): PackageAnnotations
    {
        $collected = array_values(TestContainer::collector($classes)->getPackages())[0];

        return new PackageAnnotations(
            $package,
            null,
            $collected->classAttributes(),
            $collected->methodAttributes(),
            $collected->propertyAttributes(),
        );
    }
}
