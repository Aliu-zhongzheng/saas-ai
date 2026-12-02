<?php

return [
    // UI 默认值，仅作前端默认提示，后端绝不据此截断
    'default_rows'     => 50,
    // 防滥用硬上限，超过直接拒绝并提示拆分，不静默截断
    'max_rows'         => 50000,
    // 分批查询大小，控制内存
    'chunk_size'       => 100,
    // 勾选模式单次最多 id 数
    'max_selection'    => 5000,
    'tmp_dir'          => storage_path('app/tmp'),
];
