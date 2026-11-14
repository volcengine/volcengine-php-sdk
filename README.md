中文 | [English](README.EN.MD)

# Volcengine SDK for PHP

> 火山引擎统一 PHP SDK（`volcengine/volcengine-php-sdk`），基于 OpenAPI 生成、覆盖 103 个云服务。**PHP 新项目请优先使用本包**；旧体系 `volcengine/volc-sdk-php` 与产品专属包（`ve-tos-php-sdk`、`ve-rocketmq-php-sdk`）继续维护，分别供存量集成与对应产品使用。
>
> - 当前版本：v1.0.140（见 [GitHub Releases](https://github.com/volcengine/volcengine-php-sdk/releases)）
> - 安装：`composer require volcengine/volcengine-php-sdk`，详见下文
> - 官方文档：[SDK 接入文档（中文）](./docs/0-Overview-zh.md) | [English](./docs/0-Overview.md)

## Requirements

PHP 5.5 and later

## Installation & Usage

### Composer

To install the bindings via [Composer](http://getcomposer.org/), add the following to `composer.json`:

```
{
  "require": {
    "volcengine/volcengine-php-sdk": "v1.0.142"
  }
}
```

Then run `composer install`

## Getting Started

Please follow the [installation procedure](#installation--usage)

SDK 详细使用文档（凭证配置、Endpoint、Transport、超时、重试、异常处理、Debug）请参考：[SDK 接入文档](./docs/0-Overview-zh.md)

##### Endpoint 设置 #####

如果您要自定义SDK的Endpoint，可以按照以下示例代码设置：

```php
$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setAk("Your AK")
    ->setSk("Your SK")
    ->setRegion("cn-beijing")
    ->setHost("ecs.cn-beijing-autodriving.volcengineapi.com");
```

火山引擎标准的Endpoint规则说明：

| Regional 服务                                                                                                                            | Global 服务                                                                          |
|----------------------------------------------------------------------------------------------------------------------------------------|------------------------------------------------------------------------------------|
| `{service}.{region}.volcengineapi.com` <br> 例如：云服务ecs在cn-beijing-autodriving Region域名为： `ecs.cn-beijing-autodriving.volcengineapi.com` | `{service}.volcengineapi.com` <br> 例如：访问控制iam为Global服务，域名为：`iam.volcengineapi.com` |

注：

- Service中存在_符号时，Endpoint时需转为-符号。存在大写字母时需转成小写。

##### SDK 示例 #####

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setAk("Your AK")
    ->setSk("Your SK")
    ->setRegion("cn-beijing");

$apiInstance = new \Volcengine\Vpc\Api\VPCApi(
    // If you want use custom http client, pass your client which implements `GuzzleHttp\ClientInterface`.
    // This is optional, `GuzzleHttp\Client` will be used as default.
    new GuzzleHttp\Client(),
    $config
);

$body = new \Volcengine\Vpc\Model\CreateVpcRequest();
$body->setClientToken("token-123456789")
    ->setCidrBlock("192.168.0.0/16")
    ->setDnsServers(array("10.0.0.1", "10.1.1.2"));

try {
    $result = $apiInstance->createVpc($body);
    print_r($result);
} catch (Exception $e) {
    echo 'Exception when calling VPCApi->createVpc: ', $e->getMessage(), PHP_EOL;
}

?>
```

## Security and privacy
This project takes security seriously. 
For vulnerability reporting and supported versions, see [SECURITY.md](SECURITY.md)

