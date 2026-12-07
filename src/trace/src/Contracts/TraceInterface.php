<?php

declare(strict_types=1);

namespace Larmias\Trace\Contracts;

interface TraceInterface
{
    /**
     * 基础信息收集
     * @var string
     */
    public const HTTP = 'http';

    /**
     * sql执行查询
     * @var string
     */
    public const SQL = 'sql';

    /**
     * 异常信息收集
     * @var string
     */
    public const EXCEPT = 'except';

    /**
     * 缓存信息收集
     * @var string
     */
    public const CACHE = 'cache';

    /**
     * 日志信息收集
     * @var string
     */
    public const LOG = 'log';

    /**
     * REDIS信息收集
     * @var string
     */
    public const REDIS = 'redis';

    /**
     * 调试信息收集
     * @var string
     */
    public const DEBUG = 'debug';

    /**
     * 是否启用
     * @param bool $enabled
     * @return TraceInterface
     */
    public function enabled(bool $enabled): TraceInterface;

    /**
     * @param string|null $outputDefault
     * @return void
     */
    public function output(?string $outputDefault = null): void;

    /**
     * @return string
     */
    public function getTitle(): string;

    /**
     * @param string|null $title
     * @return TraceInterface
     */
    public function setTitle(?string $title = null): TraceInterface;

    /**
     * 判断收集器是否存在
     * @param string $name
     * @return bool
     */
    public function hasCollector(string $name): bool;

    /**
     * 重置收集器
     * @param string $name
     * @return TraceInterface
     */
    public function resetCollector(string $name): TraceInterface;

    /**
     * 重置全部收集器
     * @return TraceInterface
     */
    public function resetAllCollector(): TraceInterface;

    /**
     * 获取指定收集器
     * @param string $name
     * @return CollectorInterface
     */
    public function getCollector(string $name): CollectorInterface;

    /**
     * 获取全部收集器
     * @return CollectorInterface[]
     */
    public function getAllCollector(): array;
}