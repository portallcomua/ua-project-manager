package ua.uaserver.projectmanager

import androidx.work.Worker
import androidx.work.WorkerParameters
import android.content.Context
import java.net.HttpURLConnection
import java.net.URL
import java.util.Base64
import org.json.JSONArray
import org.json.JSONObject

class SyncWorker(ctx: Context, params: WorkerParameters) : Worker(ctx, params) {
    override fun doWork(): Result {
        val prefs = try { SecurePrefs.get(applicationContext) } catch (_: Exception) { return Result.failure() }
        val site = prefs.getString("site", "")?.trimEnd('/') ?: ""
        val user = prefs.getString("user", "") ?: ""
        val pass = prefs.getString("pass", "") ?: ""
        if (!site.startsWith("https://") || user.isBlank() || pass.isBlank()) return Result.success()

        val auth = "Basic " + Base64.getEncoder().encodeToString("$user:$pass".toByteArray())
        val projects = ProjectStore(applicationContext)
        val tasks = TaskStore(applicationContext)

        return try {
            val snapshotText = request("$site/wp-json/uapm/v1/mobile/sync", "GET", auth, null)
                ?: return Result.retry()
            val snapshot = JSONObject(snapshotText)
            val remoteProjects = snapshot.optJSONArray("projects") ?: JSONArray()

            // Reconcile a locally queued new project with the server before sending.
            // This also prevents duplicate creation if a previous POST reached WordPress
            // but the phone lost the response before it could mark the project as synced.
            val queuedProjects = projects.pending()
            for (i in 0 until queuedProjects.length()) {
                val local = queuedProjects.getJSONObject(i)
                if (local.optInt("server_id", 0) > 0) continue
                for (j in 0 until remoteProjects.length()) {
                    val remote = remoteProjects.getJSONObject(j)
                    val same = remote.optString("name") == local.optString("name") &&
                        remote.optString("description") == local.optString("description") &&
                        remote.optString("project_type") == local.optString("project_type") &&
                        remote.optString("status") == local.optString("status") &&
                        remote.optString("version") == local.optString("version") &&
                        remote.optString("website_url") == local.optString("website_url")
                    if (same && remote.optInt("id", 0) > 0) {
                        projects.markSynced(local.optString("client_uuid"), remote.optInt("id"))
                        break
                    }
                }
            }

            for (i in 0 until remoteProjects.length()) projects.mergeServer(remoteProjects.getJSONObject(i))
            snapshot.optJSONArray("tasks")?.let { rows ->
                for (i in 0 until rows.length()) tasks.mergeServer(rows.getJSONObject(i))
            }

            val pendingProjects = projects.pending()
            val pendingTasks = JSONArray()
            for (task in tasks.pending()) pendingTasks.put(task)

            if (pendingProjects.length() == 0 && pendingTasks.length() == 0) return Result.success()

            val payload = JSONObject()
                .put("projects", pendingProjects)
                .put("tasks", pendingTasks)
            val savedText = request("$site/wp-json/uapm/v1/mobile/sync", "POST", auth, payload.toString())
                ?: return Result.retry()
            val saved = JSONObject(savedText)

            val projectMappings = saved.optJSONArray("project_sync") ?: JSONArray()
            val savedProjects = saved.optJSONArray("projects") ?: JSONArray()
            val mappedUuids = mutableSetOf<String>()
            for (i in 0 until projectMappings.length()) {
                val mapping = projectMappings.getJSONObject(i)
                val uuid = mapping.optString("client_uuid")
                val serverId = mapping.optInt("server_id", 0)
                if (uuid.isNotBlank() && serverId > 0) {
                    projects.markSynced(uuid, serverId)
                    mappedUuids.add(uuid)
                }
            }

            // Backward-compatible mapping for WordPress installations that have the
            // mobile/sync endpoint but do not yet return project_sync IDs.
            val pendingRows = pendingProjects
            val usedServerIds = mutableSetOf<Int>()
            for (i in 0 until pendingRows.length()) {
                val local = pendingRows.getJSONObject(i)
                val uuid = local.optString("client_uuid")
                if (uuid.isBlank() || mappedUuids.contains(uuid)) continue
                val existingServerId = local.optInt("server_id", 0)
                var matchedId = 0
                for (j in 0 until savedProjects.length()) {
                    val remote = savedProjects.getJSONObject(j)
                    val remoteId = remote.optInt("id", 0)
                    if (remoteId <= 0 || usedServerIds.contains(remoteId)) continue
                    val same = remote.optString("name") == local.optString("name") &&
                        remote.optString("description") == local.optString("description") &&
                        remote.optString("project_type") == local.optString("project_type") &&
                        remote.optString("status") == local.optString("status") &&
                        remote.optString("version") == local.optString("version") &&
                        remote.optString("website_url") == local.optString("website_url")
                    if ((existingServerId > 0 && remoteId == existingServerId) ||
                        (existingServerId == 0 && same)) {
                        matchedId = remoteId
                        break
                    }
                }
                if (matchedId > 0) {
                    projects.markSynced(uuid, matchedId)
                    usedServerIds.add(matchedId)
                }
            }

            val savedTasks = saved.optJSONArray("tasks") ?: JSONArray()
            for (i in 0 until savedTasks.length()) {
                val task = savedTasks.getJSONObject(i)
                val uuid = task.optString("uuid")
                if (uuid.isNotBlank()) tasks.markSynced(uuid, task.optInt("revision", 1))
                tasks.mergeServer(task)
            }

            saved.optJSONArray("projects")?.let { rows ->
                for (i in 0 until rows.length()) projects.mergeServer(rows.getJSONObject(i))
            }
            Result.success()
        } catch (_: SecurityException) {
            Result.failure()
        } catch (_: Exception) {
            Result.retry()
        }
    }

    private fun request(url: String, method: String, auth: String, body: String?): String? {
        val connection = URL(url).openConnection() as HttpURLConnection
        try {
            connection.requestMethod = method
            connection.setRequestProperty("Authorization", auth)
            connection.setRequestProperty("Accept", "application/json")
            connection.connectTimeout = 15000
            connection.readTimeout = 20000
            if (body != null) {
                connection.doOutput = true
                connection.setRequestProperty("Content-Type", "application/json; charset=utf-8")
                connection.outputStream.use { it.write(body.toByteArray(Charsets.UTF_8)) }
            }
            val code = connection.responseCode
            val stream = if (code in 200..299) connection.inputStream else connection.errorStream
            val text = stream?.bufferedReader(Charsets.UTF_8)?.use { it.readText() } ?: ""
            return if (code in 200..299) text else if (code >= 500 || code == 408 || code == 429) null else throw IllegalStateException("HTTP $code")
        } finally {
            connection.disconnect()
        }
    }
}
