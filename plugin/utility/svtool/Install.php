<?php

namespace plugin\utility\svtool;

/**
 * 插件安装入口。安装器会 require 本文件并调用 Install()，
 * 用返回的 title/alias/class/desc 写入 toolbox_plugin 表。
 */
class Install
{
    public function Install()
    {
        return [
            'title' => '短视频解析工具箱',
            'alias' => 'svtool',
            'class' => 'utility\\svtool',
            'desc' => '聚合解析抖音/快手/小红书/B站/微博等 13 个平台短视频，去水印直链播放',
        ];
    }

    public function UnInstall()
    {
        $cache = app()->getRootPath() . 'runtime/svtool_cache';
        if (is_dir($cache)) {
            del_tree($cache);
        }
    }
}
