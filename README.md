# MEBSpawner

[![PocketMine-MP](https://img.shields.io/badge/PocketMine--MP-5.0-blue)](https://github.com/pmmp/PocketMine-MP)
[![PHP](https://img.shields.io/badge/PHP-8.0%2B-purple)](https://www.php.net/)
[![MEB交流群](https://img.shields.io/badge/MEB交流群-495262926-orange?style=flat-square&logo=tencentqq)](https://qun.qq.com/universal-share/share?ac=1&authKey=HJqOZiQeXeja5NyPiqbfbPPRGX6UdRYf%2FZ8jxAr5B52Bl8a2L4ZqpgQ4%2FZ2JTQ%2BG&busi_data=eyJncm91cENvZGUiOiI0OTUyNjI5MjYiLCJ0b2tlbiI6Imh4Q01pWkpkQVgvekFSK0cwbTJjWU5xdHFBMGJJN01qQVN6SmhRMUZHTmcwRzNBOXpvdlArcW1EaTRNcFI1MEsiLCJ1aW4iOiI4MjU1ODUzOTgifQ%3D%3D&data=_H46ENc_fxiIeBZm8xNKqFoGMVQ2ZbAayO2_xLQ7-24neRXx2M6uoWZqOCk2iPBw_MgYalDv4PNB8uOLvhl3ww&svctype=4&tempid=h5_group_info)

PocketMine-MP 5 刷怪点插件，支持**原版 / 自定义AI**两套刷怪点、秒级刷怪、血条显示与图形界面管理。核心亮点是 **🧠 轨迹学习系统**——生物会学习玩家走过的路线，在追击时复刻这条路线，能翻越地形、跟上高台，不再卡在原地。

## ✨ 核心亮点

> 🧠 **轨迹学习（主打功能）**：你在刷怪点附近怎么走，怪就学着怎么走。锁定目标后按学到的路线追击，带跳跃动作，可翻上高台、绕过障碍。

- **两套刷怪点**：原版生物 / 自定义AI生物严格分流，互不混刷，各自独立配置间隔、上限、越界策略与半径。
- **轨迹学习**：录制 → 匹配 → 复刻三段式，相似路线自动覆盖，越用越聪明，无需手写任何 AI 脚本。
- **目标驱动调度**：多只怪追同一目标时只筛选一次轨迹、按各自位置对齐，怪越多越省；并自动错峰削峰，避免卡顿。
- **智能回退**：没有学到合适路线或目标丢失时，自动回到基础 AI 追击，不会呆在原地。
- **开箱即用**：命令 + GUI 双通道管理，秒级刷怪间隔，血条、范围粒子、越界处理一应俱全。

## 安装

放入 `plugins/` 目录重启即可，`softdepend` 了 MEBForms / MEBMobAI / MEBWorldProtect。

- 原版生物：使用本核心内置的 `zombie`、`villager`、`squid`
- 自定义AI生物：安装 MEBMobAI 后，可用其注册的生物 ID（`zombie`/`bat`/`villager` → `MEBZombie`/`MEBBat`/`MEBVillager`）
- **血条与状态**：由 MEBMobAI 统一提供（需装 MEBMobAI，开关在其 `config.yml` → `health-bar` / `health-bar-state`）
- **GUI**：需安装 MEBForms（未安装时 `/mebsp gui` 会提示，命令仍可用）
- **轨迹学习**：需安装 MEBMobAI 才能刷自定义AI生物；总开关在本插件 `config.yml` → `learn.enabled`

## 🧠 轨迹学习系统（核心功能）

让自定义生物**学习玩家走过的路线并复刻追击**，尤其能适应上高台等地形。只对 `custom` 类型刷怪点生效，需 `learn.enabled: true`。

### 工作原理

| 阶段 | 作用 |
|------|------|
| **Phase 1 · 录制** | 玩家进入刷怪点范围且有存活 AI 生物时，按间隔记录路点（坐标、朝向、走/跳/下落/冲刺/游泳等动作），离开范围、静止超时或退出时结束并落盘。相似路线自动覆盖，避免数据无限膨胀。 |
| **Phase 2 · 匹配** | 生物锁定目标后，用自己的位置和目标位置检索最匹配的已学路线（旋转 / 缩放 / 平移对齐，含垂直方向判定）。得分达标才采用，否则回退基础 AI。 |
| **Phase 3 · 复刻追击** | 按匹配到的路线逐点追击，含跳跃动作以翻越地形。路线跑完、目标丢失或超时后自动回退基础 AI 并进入冷却。 |

### 目标驱动调度（Phase 3 性能核心）

多只怪同时追一个目标时，不再每只怪各自把全部轨迹筛一遍：

- 每只怪仍按自己的检测间隔（带随机错峰）报名；
- 协调器按 **目标 + 方向** 把怪分组，同组只做 **一次** 轨迹筛选；
- 每只怪按自己的位置对齐后各自追击，方向不会跑偏；
- 每 tick 处理的组数有上限，进一步削峰。

效果：筛选次数从「怪数 × 候选轨迹数」降到「目标组数 × 候选轨迹数」，怪越多越明显。可在配置里关闭回退到旧的单体模式。

### 快速上手

1. 用 `/mebsp create ... custom` 建一个自定义AI刷怪点，并确认该点有怪在刷。
2. 你自己在该点附近**沿想让怪学的路线走动**（上高台、绕障碍等），走到离开范围或静止 3 秒即结束一条录制。
3. `/mebsp traj` 确认轨迹已落盘（轨迹数 > 0）。
4. 之后该点的怪锁定目标时，会按学到的路线复刻追击；`/mebsp trajphase3` 查看重放状态与调度统计。

### 观测命令

- `/mebsp traj [分组键]`：查看轨迹录制统计
- `/mebsp trajmatch [分组键]`：查看轨迹匹配情况
- `/mebsp trajphase3`：查看 Phase3 重放状态与集中调度统计（注册怪数、筛选/注入次数）

## 两套刷怪点

刷怪点有 `type` 字段，严格分流，互不混刷：

| 类型 | 值 | 生物来源 | AI 机制 | 轨迹学习 |
|------|-----|---------|--------|---------|
| 原版刷怪点 | `vanilla` | 核心内置 zombie/villager/squid | MEBMobAI 自动挂组件 AI（`MobAIComponent`） | 不参与 |
| 自定义AI刷怪点 | `custom` | MEBMobAI 注册的 AIEntity 生物 | `AIEntity` 动作队列 AI | 录制/匹配/复刻 |

- 创建时用 `/mebsp create ... <类型>` 或 GUI 的"刷怪点类型"下拉选择。
- 已有刷怪点用 `/mebsp settype <ID> <vanilla|custom>` 切换；切换会清除该点旧生物，避免混留。
- 两套点各自独立配置刷新间隔、上限、越界策略、半径。

## 图形界面（GUI）

玩家在游戏内输入 **`/mebsp`** 或 **`/mebsp gui`** 打开主菜单：

| 界面 | 功能 |
|------|------|
| 主菜单 | 刷怪点总数（分原版/自定义AI）、全局上限、粒子/学习开关，进入创建/列表/重载 |
| 创建刷怪点 | 名称、半径、上限、间隔(秒)、越界策略、生物ID、**类型下拉** |
| 刷怪点列表 | 列出所有点，点击查看详情 |
| 详情 | 显示全部参数（含类型），可传送、编辑、删除 |
| 编辑参数 | 改越界策略、间隔、上限、启用开关，即时生效（类型切换用命令 `settype`） |
| 删除确认 | 二次确认，删除时一并清除该点生成的生物 |

## 命令

主命令 `/mebsp`（等同 `/mebspawn`），需 `mebspawner.command` 权限（默认 op）。

| 命令 | 说明 |
|------|------|
| `/mebsp` 或 `/mebsp gui` | 打开图形界面（需 MEBForms） |
| `/mebsp create [名称] [半径] [上限] [间隔秒] [越界策略] [类型]` | 当前位置建点，类型=`vanilla` 或 `custom` |
| `/mebsp list` | 列出所有刷怪点（含类型） |
| `/mebsp info <ID>` | 查看详情（含类型） |
| `/mebsp bounds <ID> <kill\|teleport\|none>` | 设置越界策略 |
| `/mebsp interval <ID> <秒>` | 设置刷新间隔 |
| `/mebsp settype <ID> <vanilla\|custom>` | 切换刷怪点类型（清除旧生物） |
| `/mebsp traj [分组键]` | 查看轨迹录制统计 |
| `/mebsp trajmatch [分组键]` | 查看轨迹匹配情况 |
| `/mebsp trajphase3` | 查看 Phase3 重放状态与调度统计 |
| `/mebsp remove <ID>` | 删除刷怪点（同时清怪） |
| `/mebsp tp <ID>` | 传送到刷怪点 |
| `/mebsp reload` | 重载配置 |

示例：

- 原版点：`/mebsp create 森林 8 10 5 teleport vanilla`
- 自定义AI点：`/mebsp create 试炼场 8 10 5 kill custom`

**越界策略**（每点独立）：`kill`（默认，走出半径死亡）/ `teleport`（传回中心）/ `none`（不处理）。

## 配置文件

`config.yml` 全局设置：

- `check-interval`：维护检查间隔（tick，默认 20 = 1 秒）
- `global-limit`：全局刷怪总数上限（默认 200，0 不限）
- `show-range`：是否绘制范围粒子圆环（默认 true）
- `debug`：刷怪调试日志

轨迹学习相关：

- `learn.enabled`：轨迹学习总开关（默认 true，同时控制录制与重放）
- `learn.flush-interval`：定时刷盘间隔（tick）
- `learn.debug`：学习调试日志
- `learn.trajectory.enabled`：轨迹录制开关（默认 true）
- `learn.trajectory.sample-ticks`：路点采样间隔（tick，默认 3，越小越精细）
- `learn.trajectory.observe-radius`：观察半径（格，默认 16）
- `learn.trajectory.idle-timeout` / `max-duration` / `min-points`：轨迹结束与过滤条件
- `learn.trajectory.max-per-group` / `data-file`：内存保留轨迹数与落盘文件名
- `learn.trajectory.match-min-score` / `match-min-endpoint` / `match-min-scale` / `match-max-scale` / `match-candidates`：Phase2 匹配参数（调低 `match-min-score` 更容易触发复刻）
- `learn.trajectory.phase3.enabled` / `speed` / `jump-height` / `check-interval` / `cooldown` / `waypoint-spacing` / `max-waypoints`：Phase3 重放参数
- `learn.trajectory.phase3.coordinated`：目标驱动集中调度开关（默认 true，怪多时更省）
- `learn.trajectory.phase3.max-groups-per-tick`：集中调度每 tick 最多处理的组数（默认 8，削峰）

`spawn_points.yml`：刷怪点数据，由命令/GUI 自动维护，无需手动编辑。

## 机制说明

- **秒间隔**：每个点按自己 `interval`（秒）独立计时补怪，每次最多补 1 只。
- **血量显示**：由 MEBMobAI 的 `HealthBarManager` 统一维护，头顶常显 `❤ 当前/最大`。
- **状态提示**：由 MEBMobAI 在血条下方显示当前 AI 状态（寻路中 / 追击 / 巡逻 / 逃跑 / 愤怒），开关在其 `config.yml` → `health-bar-state`。
- **越界处理**：按水平距离判定，走出半径按策略死亡/传送/不处理。
- **范围标识**：红色粒子圆环标识半径（无玩家时不绘制）。
- **停用/删点清场**：停用或删除刷怪点时，该点所有生物一并清除。
