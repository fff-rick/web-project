<?php
/**
 * 测试 Nginx 与 PHP-FPM 连接性的极简文件
 */
// 输出基础信息
echo "✅ Nginx + PHP-FPM 连接成功！\n";
echo "PHP 版本：" . PHP_VERSION . "\n";
echo "当前时间：" . date('Y-m-d H:i:s') . "\n";
echo "📌 PHP容器主机名：" . gethostname() . "\n";
echo "📌 Nginx容器主机名：" . $_SERVER['NGINX_HOSTNAME'] . "\n";
?>