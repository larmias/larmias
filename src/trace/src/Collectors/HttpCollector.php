<?php

declare(strict_types=1);

namespace Larmias\Trace\Collectors;

use Larmias\Routing\Dispatched;
use Larmias\Trace\Contracts\TraceInterface;
use Larmias\Trace\Facade\TraceContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Closure;
use function date;
use function time;
use function microtime;
use function number_format;

class HttpCollector extends BaseCollector
{
    /**
     * 前置收集处理
     * @param array $args
     * @return void
     */
    public function beforeHandle(array $args): void
    {
        /** @var ServerRequestInterface $request */
        $request = $args['request'];
        /** @var Dispatched $dispatched */
        $dispatched = $request->getAttribute(Dispatched::class);
        $baseData = [
            'begin_time' => microtime(true),
            'request_uri' => (string)$request->getUri(),
            'protocol_version' => 'HTTP' . '/' . $request->getProtocolVersion(),
            'request_method' => $request->getMethod(),
            'controller_action' => $dispatched && $dispatched->rule ? $dispatched->rule->getHandler() : '',
            'request_ip' => $request->getHeaderLine('x-real-ip') ?: $request->getServerParams()['remote_addr'] ?? 'unknown',
            'request_time' => date('Y-m-d H:i:s', time()),
        ];

        if ($baseData['controller_action'] instanceof Closure) {
            $baseData['controller_action'] = 'Closure';
        } else if (is_array($baseData['controller_action'])) {
            $baseData['controller_action'] = implode('@', $baseData['controller_action']);
        }

        $this->collect($baseData);
    }

    /**
     * 后置收集处理
     * @param array $args
     * @return void
     */
    public function afterHandle(array $args): void
    {
        /** @var ResponseInterface $response */
        $response = $args['response'];
        $baseData['run_time'] = number_format(microtime(true) - $this->data['begin_time'], 10, '.', '');
        $baseData['reqs'] = $baseData['run_time'] > 0 ? number_format(1 / $baseData['run_time'], 2) : '∞';
        $baseData['response_time'] = date('Y-m-d H:i:s', time());
        $baseData['response_status_code'] = $response->getStatusCode();
        $baseData['response_reason'] = $response->getReasonPhrase();
        $baseData['memory'] = number_format(memory_get_peak_usage(true) / 1024, 2);
        $baseData['file_load_count'] = count(get_included_files());
        $this->collect($baseData);
        TraceContext::setTitle(sprintf('[%s]%s %s [运行时间 %ss] [ 吞吐率：%sreq/s ] [内存消耗：%skb] [文件加载：%d]', date('Y-m-d H:i:s'),
            TraceContext::getBatchId(), $this->data['request_uri'], $this->data['run_time'], $this->data['reqs'], $this->data['memory'], $this->data['file_load_count']));
    }

    /**
     * @return array
     */
    public function messages(): array
    {
        $data = $this->data;
        $result[] = sprintf('请求信息 %s %s %s %s %s %s', $data['request_time'], $data['request_ip'],
            $data['protocol_version'], $data['request_method'], $data['request_uri'], $data['controller_action']);
        $result[] = sprintf('运行时间 %ss [ 吞吐率：%sreq/s ] 内存消耗：%skb 文件加载：%d', $data['run_time'], $data['reqs'], $data['memory'], $data['file_load_count']);
        foreach (TraceContext::getAllCollector() as $name => $collector) {
            if (in_array($name, [TraceInterface::SQL, TraceInterface::LOG, TraceInterface::DEBUG, TraceInterface::CACHE, TraceInterface::REDIS, TraceInterface::EXCEPT])) {
                $result[] = sprintf('%s %s', $collector->getText(), count($collector->all()));
            }
        }
        return $result;
    }

    /**
     * @return string
     */
    public function getText(): string
    {
        return 'HTTP';
    }
}