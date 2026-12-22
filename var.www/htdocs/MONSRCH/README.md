# MONSRCH (Middle-Out Nucleus SeaRCH)

![Version](https://shields.io)
![PHP](https://shields.io)
![License](https://shields.io)

> [!TIP]
> **Middle-Out Nucleus SeaRCH** — 空間分割と両端挟み撃ちによる高速検索・空間清掃エンジン


> **💡 着想の原点：HBOドラマ『シリコンバレー』シーズン1 最終話（第8話）**
>
> 本ライブラリの名称およびコア思想である **「Middle-Out（ミドルアウト：真ん中から外側へ）」** は、シリコンバレーのスタートアップ業界を描いたHBOのコメディドラマ **『シリコンバレー（Silicon Valley）』シーズン1 第8話（最終話）「Optimal Tip-to-Tip Efficiency（邦題：理想の効率性／最適効率の追求）」** から着想を得ています。
>
> **【エピソード・シーンのあらすじ】**
> テック界の祭典「TechCrunch Disrupt」の決勝プレゼン前夜、主人公リチャード率いる弱小スタートアップ「パイド・パイパー（Pied Piper）」は、競合大企業フーリー（Hooli）が自分たちの圧縮アルゴリズムを模倣・改良して発表してしまったことで絶体絶命の危機に陥ります。
> 失意のどん底にいたリチャードでしたが、ホテルの部屋で仲間（アーリック、ディネシュ、ギルフォイル）たちが繰り広げていた**「会場の観客全員を最も効率よく処理するには、端から順番に片付けるのではなく、真ん中に立って左右両方向へ同時にアプローチする（Middle-Out）べきだ」という下ネタ全開のバカバカしいホワイトボード議論（Tip-to-Tip Efficiency）**を聞いて天啓を受けます。
> 「端から順番に処理する（Top-Down / Bottom-Up）のではなく、**真ん中から外側へ同時に処理する（Middle-Out）**」という発想をデータ圧縮アルゴリズムに適用したリチャードは、一晩でプログラムを書き直し、翌日圧倒的な圧縮スコアを叩き出して大逆転優勝を果たします。
>
> **MONSRCH** は、この「端から順番に全走査（Linear Scan）するのではなく、空間の真ん中に着弾させて \(1/2^n\) へと核分裂させ、断片の両端から同時に挟み込む」という **Middle-Out の発想をデータベースの高速検索・更新・空間清掃エンジンへと昇華** させたものです。

> **⚠️ ご利用にあたっての重要な注意喚起（完全ゼロベース独自実装）**
>
> 本ライブラリ（`MONSRCH.php`）は、既存のORMやサードパーティ製ライブラリのメソッドを組み合わせて作られたものではなく、**探索アルゴリズム・非同期ソケット制御・ブルームフィルタ・SQLトークナイザのすべてをゼロ（0）から独自設計・実装した実験的かつ実践的な単一クラスエンジン**です（現在バージョン: `0.1.12`）。
> * 本番環境へ導入する際は、必ずステージング環境にて対象 RDBMS（MySQL / PostgreSQL / SQLite / SQL Server / Oracle）および実データ規模での動作検証・負荷テストを実施のうえ、自己責任にてご利用ください。
> * バグの発見や機能拡張を AI コーディングアシスタント（Gemini / Claude / Cursor 等）に依頼する場合は、同梱の **`AGENTS.md`（AI バイブコーディング開発指示書）** をコンテキストとして読み込ませてください。

**「核分裂（空間分割）× 核融合（上下爆縮挟み撃ち）× 臨界DIRECT融合 × 空白ワープ × 超空洞ボイド清掃」** による超高速データベース検索・更新・メンテナンスエンジン。

既存の `PDO` インスタンスにそのまま被せるだけで動作する、**純粋 PDO 準拠・フレームワーク非依存・単一ファイル完結（`MONSRCH.php`）** の PHP ライブラリです。B-Tree インデックスが効かない非インデックス条件の検索や、大量の物理削除によって生じた巨大な欠番（歯抜け ID）を含む数百万〜数千万行規模のテーブルに対して、スキーマ変更なしで圧倒的な探索速度・ロック回避更新・空洞検出＆孤児データ清掃・物理ストレージ回収を実現します。

---

## 目次

1. [特徴とアーキテクチャ](#1-特徴とアーキテクチャ)
2. [アルゴリズム・ブルームフィルタ・空白ワープ解説](#2-アルゴリズムブルームフィルタ空白ワープ解説)
3. [数理モデル・正規化3テーブル・4種空間分解設計](#3-数理モデルmonsrch-を支える-7-つの核nucleus方程式正規化3テーブル4種空間分解設計)
4. [実測ベンチマーク（200万件×3テーブル＝計600万件環境）](#4-実測ベンチマーク200万件3テーブル計600万件環境)
5. [実践チュートリアル：パラメータの意味と使い方完全ガイド](#5-実践チュートリアルパラメータの意味と使い方完全ガイド)
6. [クラスの公開メンバー リファレンス](#6-クラスの公開メンバー-リファレンス)
7. [責任境界とセキュリティ設計](#7-責任境界とセキュリティ設計)

---

## 1. 特徴とアーキテクチャ

* **純粋 PDO 準拠・単一ファイル完結:** 外部ライブラリやフレームワークに一切依存せず、`MONSRCH.php` を 1 ファイル読み込むだけで即座に稼働します（PHP 7.1 〜 8.x 完全互換）。
* **5大 RDBMS マルチドライバ自動適応:** 渡された `PDO` ハンドラーからドライバ名とセッション設定（文字コード・SQLモード・タイムゾーン）を自動継承し、**MySQL / PostgreSQL / SQLite / SQL Server / Oracle** の方言を自動吸収します。
* **ハイブリッド実行モード（非同期並列 ＆ 同期フォールバック）:**
  * **非同期フル並列モード:** MySQL (`mysqli_poll` + `KILL QUERY`) および PostgreSQL (`pg_send_query` + `pg_cancel_query`) では、複数ソケットによる真の並列スキャンを行い、目標件数に到達した瞬間に他ソケットの実行中クエリを強制停止します。
  * **同期フォールバックモード:** 接続設定配列を省略した場合や SQLite / SQL Server / Oracle 環境では、単一 `PDO` 接続を用いた同期シーク核分裂モードへ自動的に切り替わります。
* **経年劣化した本番テーブルに強い特性:**
  * 構築直後の綺麗で連番のテーブルでは1発クエリの標準 PDO が有利な場面もありますが、長年の運用で退会削除やバッチ洗い替えが繰り返され、**歯抜け・断片化・巨大空白（Void）が蓄積した現場の本番テーブル**において真価を発揮します。
* **グローバル・システムカタログ 正規化3テーブル管理:**
  * テーブルごとに統計テーブルを量産するのではなく、DB全体で共通の親マスター（`monsrch_table_stats`）と、子明細2テーブル（未掃除ID空間：`monsrch_void_cln_stats` / 掃除済みID空間：`monsrch_deleted_spaces`）の **正規化3テーブル** で一元管理します。

---

## 2. アルゴリズム・ブルームフィルタ・空白ワープ解説

### 二段階反応：核分裂（\(1/2^n\) 連鎖分割）× 核融合（挟み込み ＆ 臨界DIRECT融合）

MONSRCH は、単なる「半分（1/2）に1回割るだけ」の検索ではありません。
テーブルの総行数 $N$ から **最適な1回のスキャン行数 $L$** と **最大分裂深度 $n$** を動的に導き出し、空間を $1/2^1 \rightarrow 1/2^2 \rightarrow 1/2^3 \rightarrow \dots \rightarrow 1/2^n$ と **連鎖的に断片化** しながら、外側（先頭・末尾）を最優先として各断片の両端から内側へ挟み込み検索を行います。さらに未探索区間が臨界サイズ（`$criticalSpan`）以下まで縮小した時点では過分裂を打ち切り、`DIRECT` 融合モードでインデックス範囲スキャン1発によって一気に刈り取ります。

ここでは **ID 1 〜 10,000（総行数 N = 10,000 行のテーブル）** を例に、実際の工程を見てみましょう。

```text
[前提] 総行数 N = 10,000行
       テーブル規模から最適なスキャン行数 L と最大分裂深度 n を自動算出
       （例: 算出されたスキャン幅 L = 250行 / 最大分裂深度 n = 5段階 ➔ 最大 2^5 = 32断片）

━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
第1段階【核分裂フェーズ (Fission)：1/2^1 → 1/2^2 → … → 1/2^n へ連鎖分割】
━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
全体空間 [ 1 ────────────────────────────────────────────────── 10,000 ]

  [n = 1: 1/2^1 (2分割)]   [ 1 ──────── 5,000 ] ｜ [ 5,001 ───── 10,000 ]
                                   ▼                     ▼
  [n = 2: 1/2^2 (4分割)]   [1──2500]｜[2501──5000]｜[5001──7500]｜[7501──10000]
                                   ▼                     ▼
  [n = 3: 1/2^3 (8分割)]   [1─1250]｜[1251─2500]｜[2501─3750]｜[3751─5000]｜...
                                   ▼                     ▼
       ：                 （未ヒットの未探索領域をリアルタイムに 1/2^n へ細分化）
       ▼
  [n = 5: 1/2^5 (最大32分割)]  1断片あたり約 312行 の極小ブロックに到達！

━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
第2段階【核融合フェーズ (Fusion)：外側優先挟み撃ち ＆ 臨界DIRECT融合】
━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
分割された各断片の「上端（ASC L行）」と「下端（DESC L行）」から、外側断片を最優先にして内側へ上下爆縮スキャン！
（未探索区間が臨界サイズ以下になったら過分裂を止め、DIRECT融合クエリ1発で刈り取り）

  ┌──── 断片1 ─────┐   ┌──── 断片k ─────┐   ┌─── 断片32 ─────┐
  │ ID: 1   (上端) │   │ ID: 5,626(上端)│   │ ID: 9,688(上端)│
  │   │            │   │   │            │   │   │            │
  │   ▼ (ASC L行)  │   │   ▼ (ASC L行)  │   │   ▼ (ASC L行)  │
  │  ★ ヒット(1件) │   │  ★ ヒット(2件) │   │  ────────────  │
  │   ▲ (DESC L行) │   │   ▲ (DESC L行) │   │   ▲ (DESC L行) │
  │   │            │   │   │            │   │   │            │
  │ ID: 312 (下端) │   │ ID: 5,937(下端)│   │ ID: 10,000(下端│
  └───────┬────────┘   └───────┬────────┘   └───────┬────────┘
          │                    │                    │
          └────────────────────┼────────────────────┘
                               ▼
                 【並列回収プール（重複排除 $seenIds）】
                 各断片から見つけた行をリアルタイムに合算！
                 ・不特定多数の検索（$limit 省略時）: 全断片の探索が完了するまで全件を回収
                 ・件数制御検索（$limit 指定時）    : ページネーションの1ページ件数等に達した瞬間に停止
                               │
                               ▼ (全断片の探索完了、または指定した $limit に到達した瞬間！)
                 【臨界収束・全ソケット強制停止】
                 他ソケットへ KILL QUERY / pg_cancel_query を発射し、
                 残りの未処理クエリをすべてキャンセルして結果を返却（ヒット件数は count() で確定）
```

### 超軽量ブルームフィルタ（Bloom Filter）とは？

ブルームフィルタは、**「そのデータ、DBに絶対ないよ！」を、DBに聞きに行く前にメモリ上で 0.01ミリ秒 で見抜く門番**です。

MONSRCH は、PHPのメモリ上に **「10個のマス目があるスタンプカード（100万件分でもたった 1.14MB の超軽量メモ）」** を持っています。

#### なんでDBを見ずに「100%ない！」と言い切れるの？（理由）
「まだDBを探してもいないのに、なんで『絶対ない』ってわかるの？」——理由はシンプルで、**「DBにいる全員分のスタンプを、あらかじめカードに押し終わっているから」** です。

1. **データを追加するとき（一度押したスタンプは絶対に消さない）:**
   データを1件入れるたびに、その `id` に決まったルールでカードにスタンプ（`1`）を押します。
   ```text
   最初のカード   : [ 0, 0, 0, 0, 0, 0, 0, 0, 0, 0 ]  ← まだ誰もいない
   id = 10 を追加 : ルールで「2番と7番」にスタンプ ─► [ 0, 0, 1, 0, 0, 0, 0, 1, 0, 0 ]
   id = 25 を追加 : ルールで「4番と7番」にスタンプ ─► [ 0, 0, 1, 0, 1, 0, 0, 1, 0, 0 ]
   ```
2. **データを探すとき（1個でも空欄があれば「絶対いない」と確定！）:**
   まだ登録されていない `id = 999` を探すと、ルール上は **「2番と5番」** にスタンプが押されているはずです。
   * 2番にはスタンプ（`1`）がある。
   * でも、**5番は空欄（`0`）のまま！**
   * もし `id = 999` が本当にDBにいるなら、追加されたときに5番にも絶対スタンプが押されているはずです。つまり、**「空欄（`0`）が1個でも残っている ＝ 過去に1回も追加されたことがない（DBに100%存在しない）」** という動かぬ証拠になります。

#### 2つの特徴と、ズルされたときの安全装置
* **「ない（0）」は 100% 当たる:** 空欄があったらDBには絶対いないので、無駄なDBアクセスを 100% カットできます。
* **「あるかも（1）」のときだけDBを探しに行く:** 別の人とスタンプの位置がたまたま全部カブること（1%未満の確率）がありますが、そのときは普通にDBを探しに行くだけなので、**「本当はあるデータを見逃す」ことは絶対にありません**。
* **MONSRCHを通さず勝手にDBを書き換えられたときの安全装置:**
  * 特殊な一括追加などでスタンプを押し切れないときは、MONSRCHが自動で**「今はカードが信用できない状態（`$bloom['reliable'] = false`）」**と判断し、門番をストップして必ずDB本体を探しに行く安全モードに切り替わります。
  * 別のツールやバッチ処理で直接DBにデータを追加したあとは、`$monsrch->sync_monsrch_stats();` を1回呼べば、スタンプカードを最新の状態に押し直せます。

### 空白ワープ（Gap-Warp）とは？

長く運用しているデータベースでは、昔のデータを大量に削除した結果、**「ID 1〜50万番まではデータがあるのに、50万1番〜499万9999番までは全部削除されて空っぽで、500万番からまたデータが始まる」** といった **巨大な歯抜け（空き地）** がよく発生します。

MONSRCH は、カタログ登録済みの既知空白地図（`void_map`）を検索・更新の開始前にメモリ上で引き算して完全にスキップするだけでなく、未検出の領域でも実際に生き残っているデータのインデックスを上下から手繰り寄せて空き地を一瞬で飛び越えます。

```text
[実際のテーブルの中身]
  ID: 1 ─── 500,000   [ 450万件分の巨大な空き地（削除済み） ]   5,000,000 ─── 6,500,000
      ▲                                                            ▲
   (データあり)                                                (データあり)

[MONSRCH のワープの動き]
  1. 既知空白地図（monsrch_void_cln_stats / monsrch_deleted_spaces）にある区間を事前除外！
  2. 生きている島 [1〜500,000] と [5,000,000〜6,500,000] だけをターゲットに核分裂・並列実行。
  3. もし後から空白区間（例: ID 2,500,000）へ新規 INSERT が入った場合は、
     invalidateOverlappedVoids() が該当空白レコードを即座に自動解除するため取りこぼしゼロ！
```

---

## 3. 数理モデル：MONSRCH を支える 7 つの核（Nucleus）方程式・正規化3テーブル・4種空間分解設計

MONSRCH の探索・更新・空間清掃は、以下の **7 つの数学的定式化** に基づいて自律制御されています。

---

### ① 最適スキャン幅 $L$ と連鎖核分裂の収束ステップ数（探索理論）

テーブルの生存実データ総数を $N$、非同期並列ソケット数を $W$ としたとき、1回の端スキャンで覗く最適行数 $L$（`computeOptimalSliceSize`）と、階層 $d$ における断片数 $N_{\text{fragments}}(d)$、および最悪収束ステップ数 $\text{MaxDepth}$ は以下の対数オーダーで定義されます。

$$L = \min\!\left(2000,\ \max\!\left(50,\ \left\lceil \frac{N}{64 \cdot \max(2, 2W)} \right\rceil\right)\right)$$

$$N_{\text{fragments}}(d) = 2^d, \quad \text{MaxDepth} = \left\lceil \log_2 \left( \frac{N}{2L} \right) \right\rceil \quad \Longrightarrow \quad \text{時間計算量: } \mathcal{O}(\log N)$$

* **解説:** 線形全走査（Linear Scan）がデータ量に比例して $\mathcal{O}(N)$ の時間を要するのに対し、空間を $1/2^1 \rightarrow 1/2^2 \rightarrow \dots \rightarrow 1/2^d$ と連鎖的に二分割しながら両端から挟み撃ちすることで、探索の深さを対数時間 $\mathcal{O}(\log N)$ へと圧縮します。

---

### ② 臨界融合（Critical Fusion）の遷移条件（通信コスト最適化）

二分割を末端（$L$ 行）まで無限に繰り返すと、クエリ発行回数とネットワーク往復のオーバーヘッドが $2^{\text{MaxDepth}}$ に膨張します。これを防ぐため、未探索区間の幅 $\Delta_{\text{rem}} = \text{innerHigh} - \text{innerLow} + 1$ が以下の **臨界スパン**（ $S_{\text{critical}}$ ） を下回った瞬間に分裂を停止し、インデックス範囲スキャン1発（`DIRECT` モード）へ相転移します。

$$S_{\text{critical}} = \max(100000,\ 64L)$$

$$\text{Mode} = \begin{cases} \text{Fission} & \text{if } \Delta_{\text{rem}} > S_{\text{critical}} \\ \text{Direct} & \text{if } \Delta_{\text{rem}} \le S_{\text{critical}} \end{cases}$$

* **解説:** 「粗い空間分割による並列ワーカーへの仕事分配（核分裂）」と「局所領域の連続シーケンシャルリード（核融合）」の損益分岐点を $S_{\text{critical}}$ で定義することで、クエリ爆発による遅延スパイクを理論的に封じ込めています。

---

### ③ 超軽量ブルームフィルタの最適ビット配列設計（確率論）

想定レコード数を $n$、許容誤検知率（False Positive Rate）を $p$（デフォルト $p = 0.01$）としたとき、メモリ上のビット配列長 $m$（ビット）およびダブルハッシュ法（FNV-1a $\times$ DJB2）の最適ハッシュ関数個数 $k$ は以下で一意に定まります。

$$m = \left\lceil -\frac{n \ln p}{(\ln 2)^2} \right\rceil, \quad k = \max\!\left(1,\ \left\lfloor \frac{m}{n} \ln 2 \right\rceil\right)$$

$$\mathbb{P}(\text{FN}) = 0, \qquad \mathbb{P}(\text{FP}) \approx \left(1 - e^{-kn/m}\right)^k \le p$$

* **解説:** $n = 1,000,000$ かつ $p = 0.01$ の場合、メモリは $m \approx 1.14\ \text{MB}$ でハッシュ回数は $k = 7$ になります。DB サーバーへ 1 回もクエリを送信することなく、不在 ID を $\mathcal{O}(k)$ の定数時間で門前払いします。

---

### ④ 補集合による 4 種空間分解モデル（集合論）

領域 $\Omega = [\mathrm{minId},\ \mathrm{maxId}]$ とスパン $S = \mathrm{maxId} - \mathrm{minId} + 1$ を4つに分解します。

$$\Omega = A \sqcup U_{\mathrm{crater}} \sqcup U_{\mathrm{scatter}} \sqcup C, \qquad S = |A| + |U_{\mathrm{crater}}| + |U_{\mathrm{scatter}}| + |C|$$

1. $A$ : 生存行（ $|A| = \mathrm{rowCount}$ ）
2. $U_{\mathrm{crater}}$ : 未掃除クレーター
3. $U_{\mathrm{scatter}}$ : 細かい欠番
4. $C$ : 掃除済み空間

* **生存実データ島（Active Islands）の導出（補集合演算）：**

$$I_{\mathrm{active}} = \Omega \setminus \left( U_{\mathrm{crater}} \cup C \right)$$

探索・更新エンジンは、開始前にメモリ上で補集合 $I_{\mathrm{active}}$ を算出することで、既知の空白地帯を一切スキャンせずにワープ（跳躍）します。

---

### ⑤ 全体空洞率（`cln_void_ratio`）と相対空洞率 30% 掃除推奨基準（空間保全理論）

全体スパン $S$ に占めるすべての物理欠番の割合を **全体空洞率**（ $R_{\mathrm{total}}$ ）、すでに掃除済み・保護済みの空間 $C$ を母集団から除外した「アクティブ清掃対象母集団 $S - |C|$」に占める未清掃削除領域の割合を **未清掃VACUUM可能空洞率**（ $R_{\mathrm{uncleaned}}$ ） と定義します。

$$R_{\mathrm{total}} = \frac{S - |A|}{S} = \frac{|U_{\mathrm{crater}}| + |U_{\mathrm{scatter}}| + |C|}{S}$$

$$R_{\mathrm{uncleaned}} = \frac{(S - |A|) - |C|}{S - |C|} = \frac{|U_{\mathrm{crater}}| + |U_{\mathrm{scatter}}|}{|A| + |U_{\mathrm{crater}}| + |U_{\mathrm{scatter}}|}$$

$$\mathrm{needsClean} = 1 \quad (R_{\mathrm{uncleaned}} \ge 0.30), \qquad \mathrm{needsClean} = 0 \quad (R_{\mathrm{uncleaned}} < 0.30)$$

* **解説:** 過去に掃除済みの歴史的空白 $|C|$ を分母・分子から除外することで、「テーブル規模が 1,000 行でも 1 億行でも、アクティブ領域の 30% 以上が新たに虫食い削除された瞬間に自動検知し、清掃完了と同時に $R_{\mathrm{uncleaned}} = 0$ へリセットする」スケール不変の保守指標を実現しています。

---

### ⑥ 飛び石インデックス跳躍による超空洞検出（疎空間探索）

標準 SQL の `LAG(id) OVER (ORDER BY id)` が全 $N$ 行の隣接比較（$\mathcal{O}(N)$）を必要とするのに対し、`cln_monsrch_void()` は最小欠番閾値 $G_{\min}$ ずつプローブ点を跳躍させながら、二分探索的アンカー特定（`findNearestRecordAtOrBefore` / `findFirstRecordAfter`）で空白区間 $[v_{\text{start}}, v_{\text{end}}]$ を一撃で飛び越えます。

$$G_{\min} = \begin{cases} \max(2,\ \text{minGapSize}) & \text{if } \text{minGapSize} > 0 \\ \max(100,\ \lfloor 0.01 \cdot |A| \rfloor) & \text{if } \text{minGapSize} \le 0 \end{cases}$$

$$\text{クエリ発行回数} \le \left\lceil \frac{S}{G_{\min}} \right\rceil \quad (\text{巨大空白区間は } 1 \text{ 回の跳躍で丸ごと通過})$$

---

### ⑦ チャンク分割更新・削除のロック時間上限定理（トランザクション制御）

範囲更新・削除（`mod_monsrch`）では、補集合 $I_{\text{active}}$ 上の生存区間をチャンクサイズ $B$（`computeOptimalChunkSize`）ごとに分割し、1回のトランザクションが保持する行ロック数を定数 $B$ 以下に厳密に抑え込みます。

$$B = \min\!\left(5000,\ \max\!\left(200,\ \left\lceil \frac{|A|}{200} \right\rceil\right)\right), \qquad \text{最大行ロック数} \le B \quad (\mathcal{O}(1)\ \text{定数上限})$$

* **解説:** 数百万行を一括更新する際のロックエスカレーションやレプリケーション遅延を防ぎ、さらに残余 ID スパンが $4B$ 以下の極小区間では事前 `SELECT` を省略する単発ダイレクト融合へ自動切替します。


### グローバル・システムカタログ 正規化3テーブル構造

```text
┌──────────────────────────────────────────────────────────────┐
│ 1. monsrch_table_stats（親マスター：テーブル全体＆空洞地図）   │
├──────────────────────────────────────────────────────────────┤
│ PK  id                    (自動採番 table_id)                │
│ UQ  table_name            (対象テーブル名)                   │
│     pk_column             (主キーカラム名)                   │
│     row_count             (生存実データ総数 ※論理削除含む)   │
│     min_id / max_id       (主キーID境界)                     │
│     cln_void_ratio        (全体空洞率 0.0〜1.0)              │
│     uncleaned_void_ratio  (未清掃VACUUM可能空洞率 0.0〜1.0)  │
│     cln_needs_clean       (未清掃空洞率 30%以上で 1 に点灯)  │
│     is_alive              (テーブル生存フラグ 1/0)           │
│     bloom_blob            (生存空間マスター地図バイナリ)     │
│     updated_at            (最終更新日時)                     │
└─────────────┬────────────────────────────────┬───────────────┘
              │ 1 : N (table_id)               │ 1 : N (table_id)
              ▼                                ▼
┌──────────────────────────────────┐  ┌──────────────────────────────────┐
│ 2. monsrch_void_cln_stats        │  │ 3. monsrch_deleted_spaces        │
│   （⚠️ 未掃除ID空間：清掃待ち）   │  │   （✅ 掃除済みID空間：保護済み）  │
├──────────────────────────────────┤  ├──────────────────────────────────┤
│ PK  id                           │  │ PK  id                           │
│ FK  table_id                     │  │ FK  table_id                     │
│     start_id   (未掃除開始ID)    │  │     start_id   (掃除済開始ID)    │
│     end_id     (未掃除終了ID)    │  │     end_id     (掃除済終了ID)    │
│     gap_size   (未掃除欠番数)    │  │     gap_size   (掃除済欠番数)    │
│     cleaned_rows (清掃済孤児数)  │  │     cleaned_rows (清掃済孤児数)  │
│     detected_at(検出日時)        │  │     cleaned_at (清掃完了日時)    │
└──────────────────────────────────┘  └──────────────────────────────────┘
```

### アーキテクチャ・フロー図（Mermaid）

```mermaid
flowchart TD
    A[クエリ入力: exe_monsrch / mod_monsrch] --> B{主キー単一検索?}
    B -- Yes --> C[ブルームフィルタ照合]
    C -- 0: 不在確定 --> D[即時返却 / DBクエリ 0回]
    C -- 1: 存在可能性 --> E[既知空白マップ事前除外]
    B -- No --> E
    E --> F[核分裂: 1/2^n 空間分割]
    F --> G[核融合: 外側優先挟み撃ち ASC / DESC]
    G --> H{残り幅 <= 臨界スパン?}
    H -- Yes --> I[DIRECT 融合スキャン]
    H -- No --> F
    G --> J{目標件数到達?}
    I --> J
    J -- Yes --> K[KILL QUERY / pg_cancel_query 強制停止]
    K --> L[結果返却]
```

### 正規化3テーブル ER 図（Mermaid）

```mermaid
erDiagram
    monsrch_table_stats ||--o{ monsrch_void_cln_stats : "table_id (未掃除空間)"
    monsrch_table_stats ||--o{ monsrch_deleted_spaces : "table_id (掃除済み空間)"

    monsrch_table_stats {
        int id PK
        string table_name UK
        string pk_column
        bigint row_count
        bigint min_id
        bigint max_id
        double cln_void_ratio
        double uncleaned_void_ratio
        tinyint cln_needs_clean
        tinyint is_alive
        blob bloom_blob
        datetime updated_at
    }

    monsrch_void_cln_stats {
        int id PK
        int table_id FK
        bigint start_id
        bigint end_id
        bigint gap_size
        bigint cleaned_rows
        datetime detected_at
    }

    monsrch_deleted_spaces {
        int id PK
        int table_id FK
        bigint start_id
        bigint end_id
        bigint gap_size
        bigint cleaned_rows
        datetime cleaned_at
    }
```

---

## 4. 実測ベンチマーク（200万件×3テーブル＝計600万件環境）

MySQL 8.0（InnoDB・非同期8並列ソケット）環境にて、各 2,000,000 件（`id: 1〜500,000` および `id: 5,000,000〜6,499,999`、中央に `4,499,999` 件分の空白区間）を持つ3テーブル構成で検証した実測値です。

| 検証シナリオ | ① 標準 PDO (未使用) | ② MONSRCH 同期核分裂 | ③ MONSRCH 非同期フル | 特徴・評価 |
| :--- | :---: | :---: | :---: | :--- |
| **テスト1-A：非インデックス中間検索**<br>`WHERE tax_code = 'TX-5500000'` *(構築直後の連番状態)* | **151.9 ms** | 987.8 ms | 326.9 ms | 穴のない連番状態では1発クエリの標準PDOが有利（分割クエリ往復分の差）。 |
| **テスト1-B：非インデックス中間検索**<br>*(空洞率 85.5%・多重虫食い荒廃状態)* | 60.3 ms | 113.4 ms | **41.1 ms** | 空白事前ワープ＋臨界DIRECT融合により、荒れた本番環境では **1.5倍高速** に逆転。 |
| **テスト2：末尾付近の非インデックス検索**<br>`WHERE tax_code = 'TX-6499949'` | 242.2 ms | **5.8 ms** | **3.0〜7.6 ms** | 下端 `DESC` 爆縮スキャン1発目で即命中（**41〜80倍高速**）。 |
| **テスト3：巨大空白地帯の不在ID検索**<br>`WHERE id = 2500000` | 2.2〜17.2 ms | **0.10 ms** | **0.04〜0.08 ms** | ブルームフィルタ門前払いにより **DBクエリ 0回で完全遮断**。 |
| **テスト4：巨大空白跨ぎ一括更新**<br>`UPDATE ... WHERE id BETWEEN 499000 AND 5001000` | **0.66 ms** | **0.74 ms** | **0.70 ms** | 空白事前ワープ＋ダイレクト更新融合によりロック競合ゼロで **1ms未満**。 |
| **テスト5：巨大空白検出＆孤児清掃**<br>`cln_monsrch_void(10000, ..., true)` | 1,024.3 ms | **62.5 ms** | **61.3 ms** | 飛び石跳躍で全空洞を特定（**16.7倍高速**）。孤児42.5万件削除＋`OPTIMIZE TABLE` まで約10秒で完了。 |

---

## 5. 実践チュートリアル：パラメータの意味と使い方完全ガイド

ここでは、一般的な **会員テーブル（`users`）** を例にして、SQLの書き方や各メソッドに渡す引数の意味を1つずつ解説します。

### ステップ1：初期セットアップ（MONSRCHの起動）

普段使っている `PDO` をそのまま渡すだけで準備完了です。初回起動時にシステムカタログ 3 テーブル（`monsrch_table_stats` / `monsrch_void_cln_stats` / `monsrch_deleted_spaces`）が自動生成され、`users` テーブルに一意の `table_id` が自動採番されます。

```php
<?php
require_once __DIR__ . '/MONSRCH.php';

// いつものPDO接続
$pdo = new PDO('mysql:host=127.0.0.1;dbname=shop_db;charset=utf8mb4', 'db_user', 'db_pass', [
	PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

// 'users' テーブル専用のMONSRCHエンジンを起動
// （第3引数にDB接続情報を渡すと、8並列ソケットによるフルパワーモードで動作します）
$monsrch = new MONSRCH($pdo, 'users', [
	'host'     => '127.0.0.1',
	'port'     => 3306,
	'user'     => 'db_user',
	'password' => 'db_pass',
]);

// ※第3引数を省略すると、単一PDO接続での「同期核分裂モード」で動作します
// $monsrch = new MONSRCH($pdo, 'users');
```

---

### ステップ2：安全なSQLの組み立て方（`esc_monsrch` の使い方）

`esc_monsrch()` は、**「SQL文の中の穴埋め（プレースホルダ）」に、ユーザー入力値などの変数を安全に埋め込むためのメソッド** です。SQLインジェクションを防ぎながら、実行可能な完成済みSQL文字列を作ります。

#### パターンA：名前付きプレースホルダ（`:名前` を使う方法）
```php
$inputEmail = 'tanaka@example.com';

$sql = $monsrch->esc_monsrch(
	'SELECT id, name, email FROM users WHERE email = :email',
	[
		':email' => $inputEmail,
	]
);
```

#### パターンB：疑問符プレースホルダ（`?` を順番に埋める方法）
```php
$sql = $monsrch->esc_monsrch(
	'SELECT id, name, plan FROM users WHERE prefecture = ? AND plan = ? AND age >= ?',
	[
		'Aichi',   // 1番目の「?」に入る値
		'PREMIUM', // 2番目の「?」に入る値
		20,        // 3番目の「?」に入る値
	]
);
```

---

### ステップ3：データを検索する（`exe_monsrch_irow` と `exe_monsrch`）

#### 1. 条件に合うデータを「1件だけ」見つけたいとき（`exe_monsrch_irow`）
```php
$sql = $monsrch->esc_monsrch(
	'SELECT id, name, email FROM users WHERE email = :email',
	[':email' => 'tanaka@example.com']
);

$user = $monsrch->exe_monsrch_irow($sql);
if ($user !== null) {
	echo "見つかりました: " . $user['name'];
}
```

#### 2. 条件に合うデータを複数件集めたいとき（`exe_monsrch`）
```php
$sql = $monsrch->esc_monsrch(
	'SELECT id, name, plan FROM users WHERE prefecture = :pref AND plan = :plan',
	[
		':pref' => 'Aichi',
		':plan' => 'PREMIUM',
	]
);

// 第2引数を省略（null）すると全断片から一致全件を収集、数値（例: 10）を渡すと10件到達で即停止
$users = $monsrch->exe_monsrch($sql, 10);
```

---

### ステップ4：データを追加・更新・削除する（`mod_monsrch`）

```php
// 1. 新規登録（既知の空白区間へ挿入された場合は該当空白レコードを自動無効化）
$insSql = $monsrch->esc_monsrch(
	'INSERT INTO users (name, email, plan) VALUES (:name, :email, :plan)',
	[':name' => '鈴木一郎', ':email' => 'suzuki@example.com', ':plan' => 'FREE']
);
$insertedRows = $monsrch->mod_monsrch($insSql);

// 2. 範囲を指定した一括更新（既知空白マップ事前ワープ＋チャンク分割更新）
$updSql = $monsrch->esc_monsrch(
	'UPDATE users SET status = :new_status WHERE id BETWEEN :start_id AND :end_id AND status = :old_status',
	[
		':new_status' => 'WITHDRAWN',
		':start_id'   => 100000,
		':end_id'     => 500000,
		':old_status' => 'INACTIVE',
	]
);
$updatedCount = $monsrch->mod_monsrch($updSql, 500);
```

---

### ステップ5：超空洞（Void）の清掃・孤児データ削除・物理ストレージ回収（`cln_monsrch_void`）

```php
// 未掃除ID空間（monsrch_void_cln_stats）を清掃して掃除済みID空間（monsrch_deleted_spaces）へ昇格させ、
// 子テーブル(user_logs)の孤児データ(user_id)を削除し、さらに OPTIMIZE TABLE / VACUUM ANALYZE も実行する
$cleaned = $monsrch->cln_monsrch_void(10000, 20, 'user_logs', 'user_id', 50000, true);
```

#### システムカタログ 3 テーブルを横断確認する SQL 例
```sql
SELECT
	t.id AS table_id,
	t.table_name,
	t.row_count,
	ROUND(t.cln_void_ratio * 100, 1) AS total_void_pct,
	ROUND(t.uncleaned_void_ratio * 100, 1) AS uncleaned_void_pct,
	t.cln_needs_clean,
	t.is_alive
FROM monsrch_table_stats t
WHERE t.cln_needs_clean = 1;
```

---

## 6. クラスの公開メンバー リファレンス

外部から参照できる公開定数は **`MONSRCH::VERSION`（現在のバージョン文字列：`'0.1.12'`）** のみであり、誤って内部状態（テーブル名・ソケットプール・ブルームフィルタ配列など）を書き換えられる事故を防ぐため **`public` プロパティは一切公開していません**（すべて `private` で厳格にカプセル化されています）。

---

### 一覧サマリー

| メソッド名 | 用途・役割 | 戻り値 |
| :--- | :--- | :--- |
| `__construct(...)` | インスタンス初期化・DB環境継承・カタログ登録 | `void` |
| `__destruct()` | 非同期並列ソケットプールの自動クローズ・解放 | `void` |
| `esc_monsrch(...)` | プレースホルダ（`:name` / `?`）の安全なエスケープ展開 | `string` |
| `exe_monsrch(...)` | 核分裂×核融合検索（不特定多数の全件収集 / 件数制御） | `array` |
| `exe_monsrch_irow(...)` | 1行ピンポイント検索（1件ヒットで即全並列停止） | `?array` |
| `mod_monsrch(...)` | 更新系SQL実行（`INSERT` / `UPDATE` / `DELETE` / `TRUNCATE`） | `int` |
| `sync_monsrch_stats(...)` | 外部バッチ更新後のカタログ統計・ブルームフィルタ・未掃除空間再同期 | `void` |
| `cln_monsrch_void(...)` | 未掃除ID空間の清掃・子テーブル孤児削除・物理ストレージ回収 | `array` |

---

### 1. `__construct`（コンストラクタ）

インスタンスを初期化し、基準 `PDO` の環境継承・システムカタログ登録・ブルームフィルタ復元を行います。

```php
public function __construct(
	\PDO $pdo,
	string $tableName,
	array $asyncConfig = [],
	string $primaryKey = 'id',
	int $poolSize = 8
)
```

* **引数:**
  * `$pdo` (`\PDO`): 既存の PDO インスタンス。ドライバ・DB名・エラーモード・セッション設定を自動継承します。
  * `$tableName` (`string`): 管理・検索対象となる元テーブル名。インスタンス存続中は不変の監視対象となり、`monsrch_table_stats` に自動登録されて一意の `table_id` が発行されます。
  * `$asyncConfig` (`array`, 任意): 非同期ソケット用の接続配列 `['host' => ..., 'user' => ..., 'password' => ..., 'port' => ..., 'dbname' => ...]`。空配列 `[]` を渡した場合は単一 PDO による「同期シーク核分裂モード」で動作します。
  * `$primaryKey` (`string`, 任意): 分裂基準となる数値型主キーカラム名（デフォルト: `'id'`）。
  * `$poolSize` (`int`, 任意): 非同期並列ソケット数（デフォルト: `8`、最小: `2`）。

---

### 2. `__destruct`（デストラクタ）

スクリプト終了時やインスタンス破棄時に自動実行され、確保した非同期並列ソケットプール（`mysqli` / `pg_connect`）を確実にクローズしてリソースを解放します。

```php
public function __destruct()
```

---

### 3. `esc_monsrch`（SQL プレースホルダ安全展開）

手書き生 SQL 文のプレースホルダ（`:name` および `?`）に値を安全にエスケープ・バインドし、完成済み SQL 文字列を返します。

```php
public function esc_monsrch(string $rawSql, array $params = []): string
```

* **引数:**
  * `$rawSql` (`string`): プレースホルダを含む生 SQL 文（複文インジェクション防止のため途中の `;` は禁止）。
  * `$params` (`array`, 任意): バインドする値（位置指定 `[val1, val2]` または名前付き `[':name' => val]`）。
* **戻り値:** 安全に値展開された SQL 文字列（PostgreSQL 以外では `ILIKE` を `LIKE` へ自動変換）。

---

### 4. `exe_monsrch`（核分裂×核融合 ミドルアウト検索）

\(1/2^n\) 連鎖核分裂と外側優先挟み撃ち・臨界 `DIRECT` 融合による並列検索を実行します。

```php
public function exe_monsrch(string $sql, ?int $limit = null, int $scanSliceSize = 0): array
```

* **引数:**
  * `$sql` (`string`): 完成済み `SELECT` 文（`esc_monsrch()` での事前生成を推奨）。
  * `$limit` (`?int`, 任意):
    * `null` または `0` 以下（デフォルト）：事前に件数が分からない**不特定多数の検索**として、全断片から一致データを並列収集して全件返却します（ヒット件数は `count($rows)` で取得）。
    * 正の整数（例：`20`）：ページネーションの1ページ表示件数等に到達した瞬間に全ソケットを強制停止（`KILL QUERY` / `pg_cancel_query`）します。
  * `$scanSliceSize` (`int`, 任意): 1回の挟み撃ちで各端から覗く行数 L。`0` 以下（デフォルト）の場合はテーブル総行数とソケット並列数から最適値を自動算出します。
* **戻り値:** ヒットしたレコードの連想配列リスト（`array<int, array<string, mixed>>`）。

---

### 5. `exe_monsrch_irow`（1行ピンポイント検索）

1件ヒットした瞬間に全並列クエリを強制停止して結果を返す、1行取得専用ショートカットです。

```php
public function exe_monsrch_irow(string $sql, int $scanSliceSize = 0): ?array
```

* **引数:**
  * `$sql` (`string`): 完成済み `SELECT` 文。
  * `$scanSliceSize` (`int`, 任意): 1端スキャン幅 L（`0` 以下の場合は自動算出）。
* **戻り値:** 見つかった1行の連想配列、または見つからない場合は `null`。

---

### 6. `mod_monsrch`（更新系クエリ実行・空白ワープ分割更新）

データの追加・更新・削除・初期化（`INSERT` / `UPDATE` / `DELETE` / `TRUNCATE`）を実行し、システムカタログとブルームフィルタを自動更新します。既知の空白区間へ新規 `INSERT` が入った場合は該当空白レコードを即座に自動解除します。

```php
public function mod_monsrch(string $sql, int $scanSliceSize = 0): int
```

* **引数:**
  * `$sql` (`string`): 完成済みの `INSERT` / `UPDATE` / `DELETE` / `TRUNCATE` 文。
  * `$scanSliceSize` (`int`, 任意): `UPDATE` / `DELETE` 時の1チャンクあたりの処理行数。`0` 以下（デフォルト）の場合はテーブル総行数から最適値を自動算出します。
* **戻り値:** 影響を受けた行数（`int`）。

---

### 7. `sync_monsrch_stats`（システムカタログ＆ブルームフィルタ＆未掃除空間再同期）

MONSRCH を経由せず、外部バッチや別システムから直接テーブルが更新された際に、親カタログ（`monsrch_table_stats`）の行数・境界・空洞率・掃除推奨フラグ・ブルームフィルタ、および未掃除ID空間（`monsrch_void_cln_stats`）を実データと再同期します。

```php
public function sync_monsrch_stats(bool $asCleanBaseline = false): void
```

* **引数:**
  * `$asCleanBaseline` (`bool`, 任意): `true` の場合は初期空白を保護済み空間（`monsrch_deleted_spaces`）としてベースライン登録します（デフォルト: `false`）。
* **戻り値:** なし（`void`）。

---

### 8. `cln_monsrch_void`（未掃除ID空間の清掃・孤児データ削除・物理ストレージ回収）

未掃除ID空間（`monsrch_void_cln_stats`）の巨大空白区間を清掃して掃除済みID空間（`monsrch_deleted_spaces`）へ昇格させます。子テーブルを指定した場合は孤児データも安全に分割削除し、`$reclaimStorage = true` 指定時は RDBMS 別の物理断片化回収（`VACUUM ANALYZE` / `OPTIMIZE TABLE` 等）も実行します。

```php
public function cln_monsrch_void(
	int $minGapSize = 0,
	int $maxVoids = 20,
	?string $orphanTable = null,
	?string $orphanFkColumn = null,
	int $cleanChunkSize = 50000,
	bool $reclaimStorage = false
): array
```

* **引数:**
  * `$minGapSize` (`int`, 任意): 最小欠番サイズ（0以下は総数の1%を自動採用）。
  * `$maxVoids` (`int`, 任意): 最大検出区間数（デフォルト: 20）。
  * `$orphanTable` (`?string`, 任意): 孤児削除対象の子テーブル名。
  * `$orphanFkColumn` (`?string`, 任意): 子テーブルの外部キーカラム名。
  * `$cleanChunkSize` (`int`, 任意): 削除チャンクのID幅（デフォルト: 50000）。
  * `$reclaimStorage` (`bool`, 任意): true時は物理断片化回収を実行。
* **戻り値:** 検出・処理された空白区間の配列 `[['table_id' => int, 'start_id' => int, 'end_id' => int, 'gap_size' => int, 'cleaned_rows' => int], ...]`。

---

## 7. 責任境界とセキュリティ設計

* **エラーハンドリングの完全継承:** 初期化時に基準 `PDO` の `PDO::ATTR_ERRMODE`（`ERRMODE_EXCEPTION` / `ERRMODE_WARNING` / `ERRMODE_SILENT`）を継承し、クラス内部のすべてのエラー出力を呼び出し元のポリシーに統一します。
* **責任境界の明確化:** 本クラスは「構文上の安全性（`esc_monsrch()` による型安全なリテラル展開・識別子クォート検証・演算子ホワイトリスト検証・複文遮断）」を保証します。`esc_monsrch()` を通さずに直書き SQL を渡す場合の入力値サニタイズや業務ロジックの正当性は、呼び出し側の責任範囲となります。
