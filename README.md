# MiniNote

Amazon Linux 上で動作する多対多リレーションシップの学習用アプリ。
PHP（フレームワークなし）・Apache・MariaDB/MySQL・HTML/CSS を使用する。
著者・コメント・ログイン機能は課題の対象外。

## 機能

- 記事の一覧・詳細・作成・編集・削除
- タグの作成・編集・削除、記事数の表示
- 記事への複数タグの設定とタグ別の絞り込み
- PDO のプリペアドステートメント、HTML エスケープ、CSRF 対策
- 記事とタグの関連更新をトランザクションで実行

## データベース設計

```mermaid
erDiagram
    articles ||--o{ article_tags : has
    tags ||--o{ article_tags : has
    articles {
        int id PK
        varchar title
        text body
        timestamp created_at
        timestamp updated_at
    }
    tags {
        int id PK
        varchar name UK
    }
    article_tags {
        int article_id PK,FK
        int tag_id PK,FK
    }
```

中間テーブル article_tags の複合主キーにより、同じ組み合わせの重複登録を防ぐ。
外部キーの ON DELETE CASCADE により記事・タグの削除時に関連行だけを自動削除する。
タグを削除しても記事自体は削除されない。

## Amazon Linux 2023 での起動

PHP 8.1 以上（PDO MySQL 拡張必須）、Apache 2.4、MariaDB/MySQL が必要。
すでに LAMP が稼働している場合、インストール作業は不要。

### 1. リポジトリ取得

```bash
sudo git clone https://github.com/2505059-dot/pj261204.git /var/www/mininote
cd /var/www/mininote
```

Apache、PHP、MariaDB は使用中の環境に合わせて準備する。
AL2023 の新規環境では、例として次のパッケージを使用できる（提供バージョンは環境による）。

```bash
sudo dnf install -y git httpd php8.3 php8.3-pdo php8.3-mysqlnd mariadb105-server
sudo systemctl enable --now mariadb httpd
```

### 2. DB 初期化

MariaDB 管理者として実行する。コンテナ運用の場合は同じ SQL を対象 DB コンテナへ入力する。

```bash
sudo mariadb < database/schema.sql
sudo mariadb < database/seed.sql
sudo mariadb
```

seed.sql は新規データベースに一度だけ実行する。
以下のパスワードは自分で決めた値に置き換える。

```sql
CREATE USER 'mininote'@'127.0.0.1' IDENTIFIED BY 'REPLACE_WITH_STRONG_PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE ON mininote.* TO 'mininote'@'127.0.0.1';
EXIT;
```

### 3. DB 接続設定

```bash
sudo cp config.example.php config.php
sudo chmod 640 config.php
sudo chown root:apache config.php
sudo vi config.php
```

config.php の password を先ほどの値に変更する。
DB が別コンテナの場合は接続可能なホスト・ポート・DB ユーザーの接続元設定に合わせる。
環境変数 DB_HOST / DB_PORT / DB_NAME / DB_USER / DB_PASSWORD でも上書きできる。
config.php は Git 管理対象外であり、Web 公開ディレクトリの外に置く。

### 4. Apache の設定

既存サイトを変更せず、/mininote/ にアプリを追加する例。

```bash
sudo tee /etc/httpd/conf.d/mininote.conf >/dev/null <<'EOF'
Alias /mininote/ /var/www/mininote/public/
<Directory /var/www/mininote/public>
    Options -Indexes
    AllowOverride None
    Require all granted
    DirectoryIndex index.php
</Directory>
EOF
sudo apachectl configtest
sudo systemctl reload httpd
```

PHP-FPM を利用する環境では PHP の Apache 連携が有効であることを確認する。
SELinux が Enforcing の場合は必要に応じて公開ファイルのコンテキストと DB 接続ポリシーを適切に設定する。

ブラウザから http://EC2のIP/mininote/ にアクセスする。
セキュリティグループで HTTP へのアクセス元を自分の IP など必要な範囲に制限すること。
このアプリにログイン機能はないため、インターネット全体への公開は想定していない。

## 動作確認・提出

```bash
php -l public/index.php
php -l config.example.php
```

1. 記事一覧を開き、同じタグが複数の記事に表示されることを確認する。
2. 記事を作り、複数のタグにチェックを入れて保存する。
3. タグをクリックして、該当する記事だけに絞り込めることを確認する。
4. 記事の編集でタグを変更し、関連が更新されることを確認する。
5. タグを削除しても記事が残ることを確認する。
6. 記事一覧・編集画面などのスクリーンショットを提出する。
