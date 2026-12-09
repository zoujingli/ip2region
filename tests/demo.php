<?php

/**
 * IP2Region 演示脚本
 *
 * 功能说明：
 * - 展示IP2Region库的基本使用方法
 * - 演示IPv4和IPv6地址查询功能
 * - 展示 content 缓存策略和数据库加载
 * - 查询结果断言和运行时统计信息展示
 *
 * 演示内容：
 * 1. IPv4地址查询演示 - 展示常见公网地址的查询结果
 * 2. IPv6地址查询演示 - 展示公网地址和特殊用途地址的查询结果
 * 3. 详细信息查询 - 展示完整的IP信息结构
 * 4. 数据库加载状态 - 展示当前实例的加载情况
 * 5. 性能统计信息 - 内存使用和IO统计
 * 6. 批量查询演示 - 批量处理多个IP地址
 *
 * 说明：
 * - 展示当前数据库的公网查询结果，以逐条原始查询核对批量结果。
 * - 特殊用途地址期望值来自库内 IANA/RFC 特殊地址识别规则。
 * - 普通 IPv6 公网地址查询需要预先准备 ip2region_v6.xdb。
 * - 缺少 IPv6 数据库时跳过对应样本；结果不符或其他异常以退出码 1 结束。
 *
 * 运行方式：
 * php tests/demo.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

echo "=== Ip2Region 演示 ===\n\n";

try {
    // 创建查询器实例
    $searcher = new Ip2Region("content");
    $failures = array();

    $batchExpected = array();
    $showPublicIp = function ($ip) use ($searcher, &$batchExpected) {
        $formatted = $searcher->simple($ip);
        $raw = $searcher->search($ip);
        if ($formatted === null || $formatted === '' || $raw === '') {
            throw new RuntimeException("{$ip} 公网查询结果为空");
        }
        $batchExpected[$ip] = $raw;
        echo "  {$ip} => {$formatted}\n";
    };

    echo "1. IPv4 查询演示:\n";
    foreach (array('113.117.234.114', '61.142.118.231', '202.96.134.133', '180.76.76.76', '114.114.114.114', '223.5.5.5') as $ip) {
        $showPublicIp($ip);
    }

    echo "\n2. IPv6 查询演示:\n";
    $dbInfo = $searcher->getDatabaseInfo();
    if (!empty($dbInfo['v6_path'])) {
        foreach (array('2400:3200::1', '2606:4700:4700::1111', '2400:da00::6666') as $ip) {
            $showPublicIp($ip);
        }
    } else {
        echo "  公网 IPv6 查询跳过: 缺少 IPv6 数据库\n";
    }
    if ($searcher->simple('::1') !== '回环地址') {
        throw new RuntimeException('::1 应识别为回环地址');
    }
    echo "  ::1 => 回环地址\n";

    echo "\n3. 详细信息查询:\n";
    $testIPs = array('61.142.118.231', '114.114.114.114', '2400:3200::1');
    foreach ($testIPs as $ip) {
        try {
            $info = $searcher->getIpInfo($ip);
            if ($info) {
                echo "  IP: {$info['ip']}\n";
                echo "    国家: {$info['country']}\n";
                echo "    省份: {$info['province']}\n";
                echo "    城市: {$info['city']}\n";
                echo "    ISP: {$info['isp']}\n";
                echo "    版本: {$info['version']}\n\n";
            }
        } catch (Throwable $e) {
            if (strpos($e->getMessage(), 'IPv6 查询需要下载') !== false) {
                echo "  {$ip} => 跳过: 缺少 IPv6 数据库\n\n";
                continue;
            }

            $failures[] = sprintf('%s detail query threw `%s`', $ip, $e->getMessage());
            echo "  {$ip} => 错误: " . $e->getMessage() . "\n\n";
        }
    }

    echo "4. 数据库加载状态:\n";
    $dbInfo = $searcher->getDatabaseInfo();
    echo "  IPv4已加载: " . ($dbInfo['v4_loaded'] ? '是' : '否') . "\n";
    echo "  IPv6已加载: " . ($dbInfo['v6_loaded'] ? '是' : '否') . "\n";
    echo "  自定义IPv4路径: " . ($dbInfo['custom_v4_path'] ?: '使用默认路径') . "\n";
    echo "  自定义IPv6路径: " . ($dbInfo['custom_v6_path'] ?: '使用默认路径') . "\n";

    echo "\n5. 性能统计:\n";
    $stats = $searcher->getStats();
    foreach ($stats as $key => $value) {
        echo "  {$key}: " . (is_bool($value) ? ($value ? '是' : '否') : $value) . "\n";
    }

    echo "\n6. 内存使用:\n";
    $memory = $searcher->getMemoryUsage();
    foreach ($memory as $key => $value) {
        echo "  {$key}: " . (is_bool($value) ? ($value ? '是' : '否') : $value) . "\n";
    }

    echo "\n7. 批量查询演示:\n";
    $batchExpected['::1'] = empty($dbInfo['v6_path']) ? '' : $searcher->search('::1');

    $batchIPs = array_keys($batchExpected);
    $batchResults = $searcher->batchSearch($batchIPs);

    foreach ($batchExpected as $ip => $expected) {
        $actual = isset($batchResults[$ip]) ? $batchResults[$ip] : null;
        $status = $actual === $expected ? '通过' : '失败';
        if ($actual !== $expected) {
            $failures[] = sprintf('%s batch expected `%s`, got `%s`', $ip, $expected, $actual);
        }

        echo "  {$ip}\n";
        echo "    期望: " . ($expected === '' ? '<空字符串>' : $expected) . "\n";
        echo "    实际: " . ($actual === '' ? '<空字符串>' : $actual) . "\n";
        echo "    状态: {$status}\n";
    }

    if (!empty($failures)) {
        echo "\n演示用例校验失败：\n";
        foreach ($failures as $failure) {
            echo "  - {$failure}\n";
        }
        exit(1);
    }
} catch (Throwable $e) {
    echo "错误: " . $e->getMessage() . "\n";
    exit(1);
}

echo "\n=== 演示完成 ===\n";
