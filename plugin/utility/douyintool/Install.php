<?php

namespace plugin\utility\douyintool;

/**
 * 插件安装入口。安装器会 require 本文件并调用 Install()，
 * 用返回的 title/alias/class/desc 写入 toolbox_plugin 表。
 */
class Install
{
    public function Install()
    {
        return [
            'title' => '抖音快手工具箱',
            'alias' => 'douyintool',
            'class' => 'utility\\douyintool',
            'desc' => '抖音/快手解析、评论、用户、直播、热榜全功能工具（游客态）',
        ];
    }

    public function UnInstall()
    {
        $cache = app()->getRootPath() . 'runtime/douyintool_cache';
        if (is_dir($cache)) {
            del_tree($cache);
        }
    }
}
