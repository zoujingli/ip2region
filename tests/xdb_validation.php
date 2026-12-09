<?php

/**
 * XDB 文件校验与上游工厂兼容测试
 *
 * 使用随包数据库验证数据边界，使用官方固定样例验证查询契约：
 * - Searcher 工厂同时兼容 int 版本号和 IPv4/IPv6 版本对象
 * - 官方 IPv4 数据修正的网段及相邻边界在三种缓存策略下查询一致
 * - 自定义数据库路径放错 IPv4/IPv6 文件时能提前报出版本不匹配
 * - 短于文件头或非 XDB 文件能被运行时校验拒绝
 */

require_once __DIR__ . '/../vendor/autoload.php';

$failures = array();

function xdbAssertSame($label, $expected, $actual)
{
    global $failures;
    if ($actual !== $expected) {
        $failures[] = sprintf('%s expected `%s`, got `%s`', $label, $expected, $actual);
    }
}

function xdbAssertExceptionContains($label, $needle, $callback)
{
    global $failures;
    try {
        $callback();
        $failures[] = sprintf('%s expected exception containing `%s`, got no exception', $label, $needle);
    } catch (Throwable $e) {
        if (strpos($e->getMessage(), $needle) === false) {
            $failures[] = sprintf('%s expected exception containing `%s`, got `%s`', $label, $needle, $e->getMessage());
        }
    }
}

$bundledV4 = __DIR__ . '/../db/ip2region_v4.xdb';
$v4File = __DIR__ . '/fixtures/ip2region_v4.xdb';
$v6File = __DIR__ . '/fixtures/ip2region_v6.xdb';

foreach (array($bundledV4, $v4File, $v6File) as $requiredFile) {
    if (!is_file($requiredFile)) {
        echo "XDB 校验测试失败：缺少数据库 {$requiredFile}\n";
        exit(1);
    }
}

$v4Sample = '1.0.1.255';
$v4Expected = '中国|福建省|福州市|中国电信|CN';
$v6Sample = '2001:4860:4860::8888';
$v6Expected = 'United States|Florida|Miami|Google LLC|US';
$v4BoundaryCases = array(
    '160.250.119.255' => 'Japan|Tokyo|Asagaya-minami|0|JP',
    '160.250.120.0'   => '印度|Maharashtra|Mumbai|Edgerede Private Limited|IN',
    '160.250.120.255' => '印度|Maharashtra|Mumbai|Edgerede Private Limited|IN',
    '160.250.121.0'   => '印度|Delhi|Delhi|Edgerede Private Limited|IN',
    '160.250.121.255' => '印度|Delhi|Delhi|Edgerede Private Limited|IN',
    '160.250.122.0'   => 'Japan|Tokyo|Asagaya-minami|0|JP',
);

foreach (array('file', 'vectorIndex', 'content') as $cachePolicy) {
    try {
        $searcher = new Ip2Region($cachePolicy, $bundledV4);
        foreach ($v4BoundaryCases as $ip => $expected) {
            xdbAssertSame('IPv4 boundary ' . $cachePolicy . ' ' . $ip, $expected, $searcher->search($ip));
        }

        $searcher = new Ip2Region($cachePolicy, $v4File, $v6File);
        $expectedRegions = array($v4Sample => $v4Expected, $v6Sample => $v6Expected, '1.0.2.0' => '');
        xdbAssertSame('mixed batch ' . $cachePolicy, $expectedRegions, $searcher->batchSearch(array_keys($expectedRegions)));
        foreach ($expectedRegions as $ip => $expected) {
            xdbAssertSame('bytes ' . $cachePolicy . ' ' . $ip, $expected, $searcher->searchByBytes(inet_pton($ip)));
        }
        xdbAssertSame('simple IPv4 ' . $cachePolicy, '中国福建省福州市【中国电信】', $searcher->simple($v4Sample));
        xdbAssertSame('simple IPv6 ' . $cachePolicy, 'United StatesFloridaMiami【Google LLC】', $searcher->simple($v6Sample));
        xdbAssertSame('simple without ISP ' . $cachePolicy, 'AustraliaQueensland', $searcher->simple('1.0.0.1'));
        xdbAssertSame('simple duplicate location ' . $cachePolicy, 'JapanTokyo【WIDE Project】', $searcher->simple('2001:200:101::1'));
    } catch (Throwable $e) {
        $failures[] = 'high-level cache policy ' . $cachePolicy . ' threw `' . $e->getMessage() . '`';
    }
}

try {
    $searcher = ip2region\xdb\Searcher::newWithFileOnly(ip2region\xdb\IPv4::default(), $v4File);
    xdbAssertSame('factory object v4 file search', $v4Expected, $searcher->search($v4Sample));
    $searcher->close();
} catch (Throwable $e) {
    $failures[] = 'factory object v4 file search threw `' . $e->getMessage() . '`';
}

try {
    $searcher = ip2region\xdb\Searcher::newWithFileOnly('4', $v4File);
    xdbAssertSame('factory numeric string v4 file search', $v4Expected, $searcher->search($v4Sample));
    $searcher->close();
} catch (Throwable $e) {
    $failures[] = 'factory numeric string v4 file search threw `' . $e->getMessage() . '`';
}

try {
    $vectorIndex = ip2region\xdb\Util::loadVectorIndexFromFile($v4File);
    $searcher = ip2region\xdb\Searcher::newWithVectorIndex(ip2region\xdb\IPv4::default(), $v4File, $vectorIndex);
    xdbAssertSame('factory object v4 vector search', $v4Expected, $searcher->search($v4Sample));
    $searcher->close();
} catch (Throwable $e) {
    $failures[] = 'factory object v4 vector search threw `' . $e->getMessage() . '`';
}

try {
    $content = ip2region\xdb\Util::loadContentFromFile($v4File);
    $searcher = ip2region\xdb\Searcher::newWithBuffer(ip2region\xdb\IPv4::default(), $content);
    xdbAssertSame('factory object v4 content search', $v4Expected, $searcher->search($v4Sample));
    $searcher->close();
} catch (Throwable $e) {
    $failures[] = 'factory object v4 content search threw `' . $e->getMessage() . '`';
}

xdbAssertExceptionContains('invalid factory version', '无效的 IP 版本', function () use ($v4File) {
    ip2region\xdb\Searcher::newWithFileOnly(5, $v4File);
});

xdbAssertExceptionContains('invalid high-level ip bytes length', '无效的 IP 字节长度', function () use ($v4File) {
    $searcher = new Ip2Region('file', $v4File);
    $searcher->searchByBytes("\x01\x02\x03\x04\x05");
});

try {
    $searcher = ip2region\xdb\Searcher::newWithFileOnly(ip2region\xdb\IPv6::default(), $v6File);
    xdbAssertSame('factory object v6 file search', $v6Expected, $searcher->search($v6Sample));
    $searcher->close();
} catch (Throwable $e) {
    $failures[] = 'factory object v6 file search threw `' . $e->getMessage() . '`';
}

try {
    $searcher = ip2region\xdb\Searcher::newWithFileOnly('6', $v6File);
    xdbAssertSame('factory numeric string v6 file search', $v6Expected, $searcher->search($v6Sample));
    $searcher->close();
} catch (Throwable $e) {
    $failures[] = 'factory numeric string v6 file search threw `' . $e->getMessage() . '`';
}

xdbAssertExceptionContains('v4 path points to v6 database', '数据库版本不匹配', function () use ($v6File) {
    $searcher = new Ip2Region('file', $v6File);
    $searcher->search('61.142.118.231');
});

xdbAssertExceptionContains('v6 path points to v4 database', '数据库版本不匹配', function () use ($v4File) {
    $searcher = new Ip2Region('file', null, $v4File);
    $searcher->searchIPv6('2400:3200::1');
});

$corruptFile = tempnam(sys_get_temp_dir(), 'ip2region-corrupt-');
file_put_contents($corruptFile, '<html>not an xdb file</html>');

xdbAssertExceptionContains('corrupt xdb file', 'XDB 数据库校验失败', function () use ($corruptFile) {
    $searcher = new Ip2Region('file', $corruptFile);
    $searcher->search('61.142.118.231');
});

@unlink($corruptFile);

if (!empty($failures)) {
    echo "XDB 校验测试失败：\n";
    foreach ($failures as $failure) {
        echo "  - {$failure}\n";
    }
    exit(1);
}

echo "XDB 校验测试通过\n";
