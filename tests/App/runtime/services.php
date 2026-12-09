<?php 
// Service automatic discovery generated at 2026-12-09 14:23:59
declare(strict_types=1);
return array (
  'providers' => 
  array (
    0 => 
    array (
      'class' => 'Larmias\\Pipeline\\Providers\\PipelineServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    1 => 
    array (
      'class' => 'Larmias\\Ai\\Providers\\AiServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    2 => 
    array (
      'class' => 'Larmias\\AsyncQueue\\Providers\\QueueServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    3 => 
    array (
      'class' => 'Larmias\\Auth\\Providers\\AuthServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    4 => 
    array (
      'class' => 'Larmias\\Cache\\Providers\\CacheServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    5 => 
    array (
      'class' => 'Larmias\\Captcha\\Providers\\CaptchaServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    6 => 
    array (
      'class' => 'Larmias\\Command\\Providers\\CommandServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    7 => 
    array (
      'class' => 'Larmias\\Constants\\Providers\\ConstantsServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    8 => 
    array (
      'class' => 'Larmias\\Crontab\\Providers\\CrontabServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    9 => 
    array (
      'class' => 'Larmias\\Database\\Providers\\DatabaseServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    10 => 
    array (
      'class' => 'Larmias\\Di\\Providers\\DiServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    11 => 
    array (
      'class' => 'Larmias\\Encryption\\Providers\\EncryptionServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    12 => 
    array (
      'class' => 'Larmias\\Engine\\Providers\\EngineServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    13 => 
    array (
      'class' => 'Larmias\\Engine\\WorkerMan\\Providers\\WorkerManServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    14 => 
    array (
      'class' => 'Larmias\\Coroutine\\Providers\\CoroutineServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    15 => 
    array (
      'class' => 'Larmias\\Event\\Providers\\EventServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    16 => 
    array (
      'class' => 'Larmias\\ExceptionHandler\\Providers\\ExceptionHandlerServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    17 => 
    array (
      'class' => 'Larmias\\Facade\\Providers\\FacadeServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    18 => 
    array (
      'class' => 'Larmias\\Dispatcher\\Providers\\DispatcherServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    19 => 
    array (
      'class' => 'Larmias\\FileWatcher\\Providers\\FileWatcherServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    20 => 
    array (
      'class' => 'Larmias\\Framework\\Providers\\BootServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    21 => 
    array (
      'class' => 'Larmias\\Http\\CSRF\\Providers\\CsrfServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    22 => 
    array (
      'class' => 'Larmias\\HttpServer\\Providers\\HttpServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    23 => 
    array (
      'class' => 'Larmias\\Lock\\Providers\\LockerServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    24 => 
    array (
      'class' => 'Larmias\\Log\\Providers\\LogServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    25 => 
    array (
      'class' => 'Larmias\\Paginator\\Providers\\PaginatorServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    26 => 
    array (
      'class' => 'Larmias\\Process\\Providers\\ProcessServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    27 => 
    array (
      'class' => 'Larmias\\Redis\\Providers\\RedisServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    28 => 
    array (
      'class' => 'Larmias\\Session\\Providers\\SessionServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    29 => 
    array (
      'class' => 'Larmias\\Client\\Providers\\ClientServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    30 => 
    array (
      'class' => 'Larmias\\SharedMemory\\Providers\\SharedMemoryServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    31 => 
    array (
      'class' => 'Larmias\\Snowflake\\Providers\\SnowflakeServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    32 => 
    array (
      'class' => 'Larmias\\Task\\Providers\\TaskServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    33 => 
    array (
      'class' => 'Larmias\\Throttle\\Providers\\ThrottleServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    34 => 
    array (
      'class' => 'Larmias\\Translation\\Providers\\TranslationServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    35 => 
    array (
      'class' => 'Larmias\\Validation\\Providers\\ValidatorServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    36 => 
    array (
      'class' => 'Larmias\\View\\Providers\\ViewServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    37 => 
    array (
      'class' => 'Larmias\\WebSocketServer\\Providers\\WebSocketServerServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    38 => 
    array (
      'class' => 'Larmias\\JWTAuth\\Providers\\JWTAuthServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    39 => 
    array (
      'class' => 'Larmias\\Trace\\Providers\\TraceServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    40 => 
    array (
      'class' => 'Larmias\\JsonRpc\\Providers\\JsonRpcServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    41 => 
    array (
      'class' => 'Larmias\\Phar\\Providers\\PharServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    42 => 
    array (
      'class' => 'Larmias\\FileSystem\\Providers\\FileSystemServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    43 => 
    array (
      'class' => 'Larmias\\Config\\Providers\\ConfigServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    44 => 
    array (
      'class' => 'Larmias\\Tinker\\Providers\\TinkerServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
    45 => 
    array (
      'class' => 'Larmias\\WebTinker\\Providers\\WebTinkerServiceProvider',
      'args' => 
      array (
        'isComposer' => true,
      ),
    ),
  ),
  'commands' => 
  array (
    0 => 
    array (
      'class' => 'Larmias\\AsyncQueue\\Commands\\QueueWork',
      'args' => 
      array (
      ),
    ),
    1 => 
    array (
      'class' => 'Larmias\\AsyncQueue\\Commands\\InfoCommand',
      'args' => 
      array (
      ),
    ),
    2 => 
    array (
      'class' => 'Larmias\\AsyncQueue\\Commands\\FlushFailedMessageCommand',
      'args' => 
      array (
      ),
    ),
    3 => 
    array (
      'class' => 'Larmias\\AsyncQueue\\Commands\\ReloadFailedMessageCommand',
      'args' => 
      array (
      ),
    ),
    4 => 
    array (
      'class' => 'Larmias\\Engine\\WorkerMan\\Commands\\Status',
      'args' => 
      array (
      ),
    ),
    5 => 
    array (
      'class' => 'Larmias\\Framework\\Commands\\Start',
      'args' => 
      array (
      ),
    ),
    6 => 
    array (
      'class' => 'Larmias\\Framework\\Commands\\Stop',
      'args' => 
      array (
      ),
    ),
    7 => 
    array (
      'class' => 'Larmias\\Framework\\Commands\\Reload',
      'args' => 
      array (
      ),
    ),
    8 => 
    array (
      'class' => 'Larmias\\Framework\\Commands\\VendorPublish',
      'args' => 
      array (
      ),
    ),
    9 => 
    array (
      'class' => 'Larmias\\Phar\\Commands\\BuildCommand',
      'args' => 
      array (
      ),
    ),
    10 => 
    array (
      'class' => 'Larmias\\Tinker\\Commands\\TinkerCommand',
      'args' => 
      array (
      ),
    ),
  ),
  'listeners' => 
  array (
    0 => 
    array (
      'class' => 'Larmias\\WebTinker\\Listener\\RegisterRoutesListener',
      'args' => 
      array (
      ),
    ),
    1 => 
    array (
      'class' => 'Larmias\\Trace\\Listeners\\HttpRequestListener',
      'args' => 
      array (
      ),
    ),
    2 => 
    array (
      'class' => 'Larmias\\Trace\\Listeners\\DatabaseQueryExecutedListener',
      'args' => 
      array (
      ),
    ),
    3 => 
    array (
      'class' => 'Larmias\\Trace\\Listeners\\LogWriteListener',
      'args' => 
      array (
      ),
    ),
    4 => 
    array (
      'class' => 'Larmias\\Trace\\Listeners\\CacheOperatorListener',
      'args' => 
      array (
      ),
    ),
    5 => 
    array (
      'class' => 'Larmias\\Trace\\Listeners\\RedisCommandListener',
      'args' => 
      array (
      ),
    ),
  ),
);