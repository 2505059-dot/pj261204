USE mininote;

-- Run once on a new database. Sample articles share tags in both directions.
START TRANSACTION;
INSERT INTO tags (name) VALUES ('AWS'), ('Linux'), ('PHP'), ('データベース'), ('Docker');
INSERT INTO articles (title, body) VALUES
('Amazon Linux で Web サーバーを構築する', 'EC2 インスタンスを起動し、Apache と PHP をインストールする。セキュリティグループを設定し、ブラウザから動作を確認する。'),
('PHP と MariaDB を接続する', 'PDO を使ってデータベースに接続する。SQL の実行にはプリペアドステートメントを利用し、ユーザー入力を安全に扱う。'),
('多対多のリレーションシップとは？', '記事には複数のタグを付けられる。また、1つのタグは複数の記事で使える。中間テーブルに記事IDとタグIDを保存すると、この関係を表現できる。'),
('Docker Compose の基本', '複数のコンテナを一つの設定ファイルで管理できる。Web サーバーとデータベースを分離して起動することができる。');
INSERT INTO article_tags (article_id, tag_id)
SELECT a.id, t.id FROM articles a JOIN tags t ON
(a.title = 'Amazon Linux で Web サーバーを構築する' AND t.name IN ('AWS','Linux','PHP')) OR
(a.title = 'PHP と MariaDB を接続する' AND t.name IN ('PHP','データベース')) OR
(a.title = '多対多のリレーションシップとは？' AND t.name IN ('PHP','データベース')) OR
(a.title = 'Docker Compose の基本' AND t.name IN ('Docker','Linux'));
COMMIT;
