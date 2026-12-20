# MEBSpawner 更新日志

[![PocketMine-MP](https://img.shields.io/badge/PocketMine--MP-5.0-blue)](https://github.com/pmmp/PocketMine-MP)
[![PHP](https://img.shields.io/badge/PHP-8.0%2B-purple)](https://www.php.net/)
[![MEB交流群](https://img.shields.io/badge/MEB交流群-495262926-orange?style=flat-square&logo=tencentqq)](https://qun.qq.com/universal-share/share?ac=1&authKey=HJqOZiQeXeja5NyPiqbfbPPRGX6UdRYf%2FZ8jxAr5B52Bl8a2L4ZqpgQ4%2FZ2JTQ%2BG&busi_data=eyJncm91cENvZGUiOiI0OTUyNjI5MjYiLCJ0b2tlbiI6Imh4Q01pWkpkQVgvekFSK0cwbTJjWU5xdHFBMGJJN01qQVN6SmhRMUZHTmcwRzNBOXpvdlArcW1EaTRNcFI1MEsiLCJ1aW4iOiI4MjU1ODUzOTgifQ%3D%3D&data=_H46ENc_fxiIeBZm8xNKqFoGMVQ2ZbAayO2_xLQ7-24neRXx2M6uoWZqOCk2iPBw_MgYalDv4PNB8uOLvhl3ww&svctype=4&tempid=h5_group_info)

---

## v1.0.1

本次更新带来**群体智能 · 共享路径**：多只生物追击同一目标时由目标驱动的集中调度器统一编排，同组共享一次轨迹筛选，各生物按自身位置对齐，生物数量越多计算开销优势越明显；同时新增**卡住自动换路线**，避免生物在同一条路线反复受阻，并修复服务器重启后刷怪点生成的生物脱离控制的问题。

### ✨ 新增

- **RouteCoordinator 集中调度**：按「目标 + 方向」对生物分组，同组仅执行一次轨迹筛选，再按自身位置对齐后追击；每 tick 处理的组数设有上限，进一步削峰。由 `config.yml` → `learn.trajectory.phase3.coordinated`（默认 `true`）与 `max-groups-per-tick`（默认 8）控制。
- **卡住自动换路线**：生物沿学习路线移动时若长时间停滞（位移几乎为零），自动将当前路线加入短期黑名单并重新选择，避免在同一条路线反复受阻。受阻生物采用单体重新选择，不影响其他生物的集中调度；黑名单到达上限或全部失效时自动回退至基础 AI。由 `config.yml` → `learn.trajectory.phase3.stuck-switch` 控制：`enabled`（默认 `true`）、`check-seconds`（默认 3 秒采样一次）、`min-move`（默认 0.5 格）、`blacklist-seconds`（默认 30 秒）、`max-blacklist`（默认 4）。

### 🔧 改进

- **重启后生物始终受控**：刷怪点生成的生物不再随世界存盘，服务器重启后不会加载旧生物，各点按上限自动重新刷满，解决此前「重启后生物脱离刷怪点控制（越界 / 数量上限 / 清场失效）」的问题。从旧版本升级时残留的失联生物会在启动后自动清理一次。由 `config.yml` → `orphan-cleanup`（默认 `true`）控制。
- **修复失联生物清理误伤**：失联生物清理不再每个维护周期扫描，改为只在启动后与「启用→停用」时各执行一次。此前周期扫描会误清玩家在刷怪点内手动放置的同类生物（其血条外观与刷出的生物一致，无法区分）；现在禁用点内玩家手动放置的生物会正常保留。
- **默认开启 Phase3**：轨迹学习智能寻路默认启用，无需额外配置。
- **精简轨迹库**：移除旧版 `learn_samples.jsonl` 与 Step3 样本系统，减少冗余文件与代码。

### 📌 兼容性

- **时间配置统一为秒**：所有以时间为长度的配置项改为秒为单位（`check-interval-seconds`、`flush-interval-seconds`、`sample-seconds`、`idle-seconds`、`max-duration-seconds`、`phase3.check-interval-seconds`、`phase3.cooldown-seconds`、`phase3.stuck-switch.check-seconds` / `blacklist-seconds`），内部自动换算为 tick。旧版 tick 键名仍兼容；`max-groups-per-tick` 表示数量而非时间，保持不变。
- 配置兼容：旧配置无需改动，新增的 `coordinated`、`max-groups-per-tick`、`stuck-switch`、`orphan-cleanup` 均使用默认值。
