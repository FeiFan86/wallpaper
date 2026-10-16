<?php
/**
 * 壁纸数据源导入器接口
 *
 * 每个具体数据源（UPX8 / IMGAPI / 必应每日 等）实现本接口，
 * 由 admin/api-sources.php 统一调度。抓取入库的公共流程（下载、MD5 去重、
 * 入库、写日志）在 includes/import_runner.php 的 admin_run_import() 中实现，
 * 导入器只负责"拿到 URL 列表"这一步。
 */
interface WallpaperImporter
{
    /**
     * 数据源元信息（用于页面展示 + 动态渲染抓取表单）
     *
     * @return array{
     *   key:string,                 // 唯一标识，如 'upx8'
     *   name:string,                // 展示名，如 'UPX8'
     *   desc:string,                // 简介
     *   home:string,                // 官网链接
     *   params:array<int,array{     // 抓取表单字段定义
     *     name:string,
     *     label:string,
     *     type:string,              // select | number | text
     *     options?:array<string,string>, // type=select 时的 选项 value=>label
     *     default?:mixed,
     *     min?:int, max?:int,
     *     required?:bool
     *   }>
     * }
     */
    public function info(): array;

    /**
     * 抓取壁纸列表（仅返回元数据，不下载图片）
     *
     * @param array $params 表单参数（已做过基础校验）
     * @return array{
     *   items:array<int,array{url:string,title:string,category_name:string,source_id:string,tags?:string}>,
     *   errors:array<int,string>
     * }
     */
    public function fetch(array $params): array;
}
