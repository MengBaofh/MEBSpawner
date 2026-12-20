# MEBSpawner

[![PocketMine-MP](https://img.shields.io/badge/PocketMine--MP-5.0-blue)](https://github.com/pmmp/PocketMine-MP)
[![PHP](https://img.shields.io/badge/PHP-8.0%2B-purple)](https://www.php.net/)
[![MEB交流群](https://img.shields.io/badge/MEB交流群-495262926-orange?style=flat-square&logo=tencentqq)](https://qun.qq.com/universal-share/share?ac=1&authKey=HJqOZiQeXeja5NyPiqbfbPPRGX6UdRYf%2FZ8jxAr5B52Bl8a2L4ZqpgQ4%2FZ2JTQ%2BG&busi_data=eyJncm91cENvZGUiOiI0OTUyNjI5MjYiLCJ0b2tlbiI6Imh4Q01pWkpkQVgvekFSK0cwbTJjWU5xdHFBMGJJN01qQVN6SmhRMUZHTmcwRzNBOXpvdlArcW1EaTRNcFI1MEsiLCJ1aW4iOiI4MjU1ODUzOTgifQ%3D%3D&data=_H46ENc_fxiIeBZm8xNKqFoGMVQ2ZbAayO2_xLQ7-24neRXx2M6uoWZqOCk2iPBw_MgYalDv4PNB8uOLvhl3ww&svctype=4&tempid=h5_group_info)
[![GitHub](https://img.shields.io/badge/GitHub-MEBSpawner-181717?style=flat-square&logo=github)](https://github.com/MengBaofh/MEBSpawner)

PocketMine-MP 5 刷怪点插件，支持**原版 / 自定义 AI**两套刷怪点、秒级刷怪、血条显示与图形界面管理。两大核心亮点：**🧠 轨迹学习**——生物学习玩家走过的路线，追击时复刻该路线，可翻越地形、适应高台；**🤝 共享路径**——多只生物追击同一目标时共享同一条已学路线，仅筛选一次、各自对齐，生物数量越多收益越明显。

## ✨ 核心亮点

> 🧠 **轨迹学习**：生物记录玩家在刷怪点附近的行动路线，锁定目标后按已学路线追击，包含跳跃动作，可翻越高台、绕过障碍。

> 🤝 **共享路径**：多只生物追击同一目标时由集中调度器统一编排，共用一条已学路线——轨迹仅筛选一次，每只生物按自身位置对齐后追击，既保持一致又降低计算开销，生物数量越多收益越明显。

- **两套刷怪点**：原版生物与自定义 AI 生物严格分流、互不混刷，各自独立配置间隔、上限、越界策略与半径。
- **轨迹学习**：录制 → 匹配 → 复刻三段式，相似路线自动覆盖，使用时间越长路线覆盖越完善，无需手写任何 AI 脚本。
- **共享路径**：按「目标 + 方向」对生物分组，同组共享一次轨迹筛选结果，再各自对齐；自动错峰削峰，避免多只生物同时计算造成卡顿。
- **智能回退**：未学到合适路线或目标丢失时，自动回退至基础 AI 追击，避免生物停滞。
- **默认可用**：命令与 GUI 双通道管理，秒级刷怪间隔，支持血条显示、范围粒子与越界处理。

## 安装

将插件放入 `plugins/` 目录并重启服务器即可使用，已 `softdepend` MEBForms / MEBMobAI / MEBWorldProtect。

- 原版生物：使用本核心内置的 `zombie`、`villager`、`squid`
- 自定义 AI 生物：安装 MEBMobAI 后，可使用其注册的生物 ID（`zombie` / `bat` / `villager` → `MEBZombie` / `MEBBat` / `MEBVillager`）
- **血条与状态**：由 MEBMobAI 统一提供（需安装 MEBMobAI，开关位于其 `config.yml` → `health-bar` / `health-bar-state`）
- **GUI**：需安装 MEBForms（未安装时 `/mebsp gui` 会提示，命令仍可用）
- **轨迹学习**：需安装 MEBMobAI 才能生成自定义 AI 生物；总开关位于本插件 `config.yml` → `learn.enabled`

## 🧠 轨迹学习

使自定义生物**学习玩家走过的路线并复刻追击**，可适应高台等复杂地形。只对 `custom` 类型刷怪点生效，需 `learn.enabled: true`。

### 工作原理

| 阶段 | 作用 |
|------|------|
| **Phase 1 · 录制** | 玩家进入刷怪点范围且有存活 AI 生物时，按间隔记录路点（坐标、朝向、走/跳/下落/冲刺/游泳等动作），离开范围、静止超时或退出时结束并落盘。相似路线自动覆盖，避免数据无限膨胀。 |
| **Phase 2 · 匹配** | 生物锁定目标后，用自己的位置和目标位置检索最匹配的已学路线（旋转 / 缩放 / 平移对齐，含垂直方向判定）。得分达标才采用，否则回退基础 AI。 |
| **Phase 3 · 复刻追击** | 按匹配到的路线逐点追击，含跳跃动作以翻越地形。路线跑完、目标丢失或超时后自动回退基础 AI 并进入冷却。 |

### 🤝 共享路径

共享路径是与轨迹学习并列的核心能力：多只生物追击同一目标时**共享同一条已学路线**，而非各自独立筛选。

多只生物同时追击同一目标时，不再由每只生物独立筛选全部轨迹：

- 每只生物按自身的检测间隔（带随机相位错峰）报名；
- 协调器按 **目标 + 方向（12 档方向桶）** 对生物分组，同组视为「同一条追击路线」，仅执行 **一次** 轨迹筛选；
- 选中的路线由全组共享，每只生物按自身位置对齐后追击——既保持路线一致，又不会因朝向不同而偏离；
- 每 tick 处理的组数设有上限，以削峰填谷，避免多只生物在同一 tick 集中计算造成卡顿。

效果：筛选次数由「生物数 × 候选轨迹数」降至「目标组数 × 候选轨迹数」，生物数量越多收益越明显；未匹配到合适路线时整组回退至基础 AI，避免生物停滞。可通过配置 `phase3.coordinated` 关闭共享路径，回退至单体模式。

### 快速上手

1. 使用 `/mebsp create ... custom` 创建一个自定义 AI 刷怪点，并确认该点已有生物生成。
2. 管理员在该点附近**按期望生物学习的路线走动**（上高台、绕障碍等），离开范围或静止 3 秒即结束一条录制。
3. `/mebsp traj` 确认轨迹已落盘（轨迹数 > 0）。
4. 此后该点的生物锁定目标时，将按已学路线复刻追击；多只生物追击同一目标时会**共享路径、仅筛选一次**；可通过 `/mebsp trajphase3` 查看重放状态与群体调度统计。

### 观测命令

- `/mebsp traj [分组键]`：查看轨迹录制统计
- `/mebsp trajmatch [分组键]`：查看轨迹匹配情况
- `/mebsp trajphase3`：查看 Phase3 重放状态与群体智能调度统计（注册生物数、筛选 / 注入次数）

## 两套刷怪点

刷怪点通过 `type` 字段区分类型，两类严格分流、不会混刷：

| 类型 | 值 | 生物来源 | AI 机制 | 轨迹学习 |
|------|-----|---------|--------|---------|
| 原版刷怪点 | `vanilla` | 核心内置 zombie / villager / squid | MEBMobAI 自动挂载组件 AI（`MobAIComponent`） | 不参与 |
| 自定义 AI 刷怪点 | `custom` | MEBMobAI 注册的 AIEntity 生物 | `AIEntity` 动作队列 AI | 录制 / 匹配 / 复刻 |

- 创建时使用 `/mebsp create ... <类型>` 或 GUI 的「刷怪点类型」下拉选项。
- 已有刷怪点使用 `/mebsp settype <ID> <vanilla|custom>` 切换；切换时会清除该点原有生物，避免类型混留。
- 两套点各自独立配置刷新间隔、上限、越界策略、半径。

## 图形界面（GUI）

玩家在游戏内输入 **`/mebsp`** 或 **`/mebsp gui`** 打开主菜单：

| 界面 | 功能 |
|------|------|
| 主菜单 | 刷怪点总数（按原版 / 自定义 AI 区分）、全局上限、粒子 / 学习开关，进入创建 / 列表 / 重载 |
| 创建刷怪点 | 名称、半径、上限、间隔（秒）、越界策略、生物 ID、**类型下拉** |
| 刷怪点列表 | 列出所有点，点击查看详情 |
| 详情 | 显示全部参数（含类型），可传送、编辑、删除 |
| 编辑参数 | 改越界策略、间隔、上限、启用开关，即时生效（类型切换用命令 `settype`） |
| 删除确认 | 二次确认，删除时一并清除该点生成的生物 |

## 命令

主命令 `/mebsp`（等同 `/mebspawn`），需要 **OP 权限**。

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
| `/mebsp remove <ID>` | 删除刷怪点（同时清除该点生物） |
| `/mebsp tp <ID>` | 传送到刷怪点 |
| `/mebsp reload` | 重载配置 |

示例：

- 原版点：`/mebsp create 森林 8 10 5 teleport vanilla`
- 自定义AI点：`/mebsp create 试炼场 8 10 5 kill custom`

**默认生物**：`create` 命令无需指定生物，建点后自动使用默认生物——原版点为 `zombie`，自定义 AI 点为 MEBMobAI 注册的第一个自定义生物（如 `MEBZombie`）。如需更换生物，可使用以下三种方式：GUI 的「生物 ID」字段、直接编辑 `spawn_points.yml`，或使用 `settype` 切换类型时自动匹配（切到 `custom` 时换成第一个自定义生物，切回 `vanilla` 时换成 `zombie`，并清除原有生物）。

**越界策略**（每点独立）：`kill`（默认，走出半径死亡）/ `teleport`（传回中心）/ `none`（不处理）。

## 配置文件

`config.yml` 全局设置：

- `check-interval-seconds`：维护检查间隔（秒，默认 1）
- `global-limit`：全局刷怪总数上限（默认 200，0 表示不限制）
- `show-range`：是否绘制范围粒子圆环（默认 true）
- `orphan-cleanup`：是否清理重启后失联的旧生物（默认 true，升级后建议保持开启）
- `debug`：刷怪调试日志

轨迹学习相关：

- `learn.enabled`：轨迹学习总开关（默认 true，同时控制录制与重放）
- `learn.flush-interval-seconds`：定时刷盘间隔（秒）
- `learn.debug`：学习调试日志
- `learn.trajectory.enabled`：轨迹录制开关（默认 true）
- `learn.trajectory.sample-seconds`：路点采样间隔（秒，默认 0.15，越小越精细）
- `learn.trajectory.observe-radius`：观察半径（格，默认 16）
- `learn.trajectory.idle-seconds` / `max-duration-seconds` / `min-points`：轨迹结束与过滤条件（前两者单位为秒）
- `learn.trajectory.max-per-group` / `data-file`：内存保留轨迹数与落盘文件名
- `learn.trajectory.match-min-score` / `match-min-endpoint` / `match-min-scale` / `match-max-scale` / `match-candidates`：Phase2 匹配参数（调低 `match-min-score` 更容易触发复刻）
- `learn.trajectory.phase3.enabled` / `speed` / `jump-height` / `check-interval-seconds` / `cooldown-seconds` / `waypoint-spacing` / `max-waypoints`：Phase3 重放参数（带 `-seconds` 的为秒）
- `learn.trajectory.phase3.coordinated`：群体智能共享路径开关（默认 true，生物数量较多时收益更明显）
- `learn.trajectory.phase3.max-groups-per-tick`：群体调度每 tick 最多处理的组数（默认 8，削峰）
- `learn.trajectory.phase3.stuck-switch.*`：卡住自动换路线——`enabled` 开关、`check-seconds` 采样间隔（秒）、`min-move` 位移阈值、`blacklist-seconds` 失败路线拉黑时长（秒）、`max-blacklist` 最多拉黑条数

`spawn_points.yml`：刷怪点数据，由命令/GUI 自动维护，无需手动编辑。

## 机制说明

- **秒间隔**：每个刷怪点按自身 `interval`（秒）独立计时补充生物，每次最多补充 1 只。
- **血量显示**：由 MEBMobAI 的 `HealthBarManager` 统一维护，头顶常显 `❤ 当前/最大`。
- **状态提示**：由 MEBMobAI 在血条下方显示当前 AI 状态（寻路中 / 追击 / 巡逻 / 逃跑 / 愤怒），开关在其 `config.yml` → `health-bar-state`。
- **卡住换路线**：重放途中若长时间停滞（无法接近目标或受地形阻挡），自动将该路线加入短期黑名单并重新选择；黑名单到期后自动解除，同时屏蔽数量设有上限，以避免无可用路线。由 `phase3.stuck-switch` 控制。
- **越界处理**：按水平距离判定，走出半径按策略死亡/传送/不处理。
- **重启行为**：刷怪点生成的生物不随世界存盘——服务器重启后不加载旧生物，各点按上限自动重新刷满，始终受控。从旧版本升级时残留的失联生物会在启动后自动清理（由 `orphan-cleanup` 控制）。
- **范围标识**：红色粒子圆环标识半径（无玩家时不绘制）。
- **停用 / 删点清场**：停用或删除刷怪点时，该点所有生物一并清除。
