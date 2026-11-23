## 情報一覧からURLを追加
### insert into "videos"
### ​select * from "knowledge_nodes"
### ​insert into "knowledge_nodes"
### ​insert into "knowledge_revisions"
### ​insert into "jobs" 
### update sessions

insert into "videos" ("youtube_id", "url", "title", "channel_title", "description", "duration_seconds", "published_at", "thumbnail_url", "view_count", "like_count", "comment_count", "statistics_fetched_at", "source_type", "registered_by", "updated_at", "created_at") 
values ('KgfFpl1njIA', 'https://www.youtube.com/watch?v=KgfFpl1njIA', '【データ医学】HIIT15分 vs 毎日1万歩：1年後のあなたの血管はどちらを選ぶか？', 
11:54 最も賢い最適解：階段1分 × 遠回り30分が描く黄金の血管地図
・Gibala, M. J., Little, J. P., MacDonald, M. J., & Hawley, J. A. (2012). Physiological adaptations to low-volume, high-intensity interval training in health and disease. The Journal of Physiology, 590(5), 1077-1084. (PMID: 22289907 / DOI: 10.1113/jphysiol.2011.224725)
#HIIT #ウォーキング #血管若返り #有酸素運動 #運動生理学 #アンチエイジング #健康科学 #一酸化窒素 #VO2max #エビデンス', 802, '2026-11-18 12:12:01', 'https://i.ytimg.com/vi/KgfFpl1njIA/hqdefault.jpg', 34938, 220, 14, '2026-11-21 09:54:21', 'youtube', 4, '2026-11-21 09:54:21', '2026-11-21 09:54:21') returning "id"
KnowledgeCandidateWriter.php#27193mslaravel
##
​select * from "knowledge_nodes" where ("video_id" = 403) and ("knowledge_nodes"."owner_id" is null or "knowledge_nodes"."owner_id" = 4) limit 1
KnowledgeCandidateWriter.php#27laravelBegin Transaction
KnowledgeNode.php#751.56mslaravel​select "owner_id" from "videos" where "videos"."id" = 403 limit 1
KnowledgeCandidateWriter.php#2747.3mslaravel
## 
​insert into "knowledge_nodes" ("video_id", "node_type", "title", "description", "status", "proposed_by", "confirmed_by", "confirmed_at", "owner_id", "updated_at", "created_at") values (403, 'video', '【データ医学】HIIT15分 vs 毎日1万歩：1年後のあなたの血管はどちらを選ぶか？', null, 'confirmed', 'human', 4, '2026-11-21 09:54:21', null, '2026-11-21 09:54:21', '2026-11-21 09:54:21') returning "id"
KnowledgeCandidateWriter.php#27laravelCommit Transaction
KnowledgeCandidateWriter.php#15377.98mslaravel
## 
​insert into "knowledge_revisions" ("action", "after", "reason", "changed_by", "revisable_id", "revisable_type", "created_at") values ('create', '{"node_type":"video","title":"【データ医学】HIIT15分 vs 毎日1万歩：1年後のあなたの血管はどちらを選ぶか？","status":"confirmed"}', '動画の登録', 4, 1127, 'App\Models\KnowledgeNode', '2026-11-21 09:54:21') returning "id"
DatabaseQueue.php#43245.73mslaravel
##
​insert into "jobs" ("queue", "attempts", "reserved_at", "available_at", "created_at", "payload") values ('default', 0, null, 1795254862, 1795254862, '{"uuid":"43c6000b-966f-4efb-ab27-ee9c98980129","displayName":"App\\Jobs\\EmbedKnowledgeNodes","job":"Illuminate\\Queue\\CallQueuedHandler@call","maxTries":3,"maxExceptions":null,"failOnTimeout":false,"backoff":"60","timeout":null,"retryUntil":null,"deleteWhenMissingModels":false,"data":{"commandName":"App\\Jobs\\EmbedKnowledgeNodes","command":"O:28:\"App\\Jobs\\EmbedKnowledgeNodes\":2:{s:7:\"nodeIds\";a:1:{i:0;i:1127;}s:11:\"afterCommit\";b:1;}","batchId":null},"createdAt":1795254861,"delay":null}') returning "id"
RegisterYouTubeVideo.php#49laravelCommit Transaction
DatabaseSessionHandler.php#19324.68mslaravel
## 
​update "sessions" set "payload" = 'eyJfdG9rZW4iOiJrSUt4bHU4Yko3ZjN0R05mbUw5WGRPWXVESTNTblkxaUd5cDhpYkZRIiwiX3ByZXZpb3VzIjp7InVybCI6Imh0dHA6XC9cL2xvY2FsaG9zdFwvdmlkZW9zIiwicm91dGUiOiJ2aWRlb3MuaW5kZXgifSwiX2ZsYXNoIjp7Im9sZCI6WyJzdGF0dXMiXSwibmV3IjpbXX0sImxvZ2luX3dlYl81OWJhMzZhZGRjMmIyZjk0MDE1ODBmMDE0YzdmNThlYTRlMzA5ODlkIjo0LCJwYXNzd29yZF9oYXNoX3dlYiI6IjUwNDJjOWMyODdiZjcyY2VhZTUwYzZmM2JhYmFmODMxNjMxZDlmYWVlODZlYzc4ZWEwM2Q3Njc2NjQ4NTgzY2IiLCJzdGF0dXMiOiJcdTUyZDVcdTc1M2JcdTMwOTJcdTc2N2JcdTkzMzJcdTMwNTdcdTMwN2VcdTMwNTdcdTMwNWZcdTMwMDIifQ==', "last_activity" = 1795254862, "user_id" = 4, "ip_address" = '172.18.0.1', "user_agent" = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36' where "id" = 'YZaR3KUdDHT4QOkHT3MUdcW024ddZsSRdcWU2s6t'