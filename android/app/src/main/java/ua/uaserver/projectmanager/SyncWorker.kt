package ua.uaserver.projectmanager

import android.content.Context
import androidx.work.Worker
import androidx.work.WorkerParameters
import java.net.HttpURLConnection
import java.net.URL
import java.util.Base64
import org.json.JSONObject

class SyncWorker(ctx: Context, params: WorkerParameters) : Worker(ctx, params) {
    override fun doWork(): Result {
        val prefs = try { SecurePrefs.get(applicationContext) } catch (_: Exception) { return Result.failure() }
        val site = prefs.getString("site", "")?.trimEnd('/') ?: ""
        val user = prefs.getString("user", "") ?: ""
        val pass = prefs.getString("pass", "") ?: ""
        if (!site.startsWith("https://") || user.isBlank() || pass.isBlank()) return Result.failure()

        val auth = "Basic " + Base64.getEncoder().encodeToString("$user:$pass".toByteArray(Charsets.UTF_8))
        val store = TaskStore(applicationContext)
        val endpoint = "$site/wp-json/uapm/v1/mobile/sync"

        return try {
            // The plugin exposes one authenticated mobile endpoint. The old /tasks URL
            // did not exist and caused every queued sync to wait/retry forever.
            val get = (URL(endpoint).openConnection() as HttpURLConnection).apply {
                requestMethod = "GET"
                setRequestProperty("Authorization", auth)
                setRequestProperty("Accept", "application/json")
                connectTimeout = 15000
                readTimeout = 20000
            }
            val getCode = get.responseCode
            if (getCode !in 200..299) {
                get.disconnect()
                return if (getCode == 401 || getCode == 403) Result.failure() else Result.retry()
            }
            val snapshotText = get.inputStream.bufferedReader(Charsets.UTF_8).use { it.readText() }
            get.disconnect()
            val snapshot = JSONObject(snapshotText)
            val serverTasks = snapshot.optJSONArray("tasks")
            if (serverTasks != null) {
                for (i in 0 until serverTasks.length()) store.mergeServer(serverTasks.getJSONObject(i))
            }

            val pending = store.pending()
            if (pending.isNotEmpty()) {
                val payload = JSONObject().put("tasks", org.json.JSONArray(pending))
                val post = (URL(endpoint).openConnection() as HttpURLConnection).apply {
                    requestMethod = "POST"
                    doOutput = true
                    setRequestProperty("Authorization", auth)
                    setRequestProperty("Content-Type", "application/json; charset=utf-8")
                    setRequestProperty("Accept", "application/json")
                    connectTimeout = 15000
                    readTimeout = 30000
                }
                post.outputStream.use { it.write(payload.toString().toByteArray(Charsets.UTF_8)) }
                val code = post.responseCode
                if (code !in 200..299) {
                    post.disconnect()
                    return if (code == 401 || code == 403 || code in 400..499) Result.failure() else Result.retry()
                }
                val body = post.inputStream.bufferedReader(Charsets.UTF_8).use { it.readText() }
                post.disconnect()
                val returned = JSONObject(body).optJSONArray("tasks")
                val revisions = HashMap<String, Int>()
                if (returned != null) {
                    for (i in 0 until returned.length()) {
                        val item = returned.getJSONObject(i)
                        val uuid = item.optString("uuid")
                        if (uuid.isNotBlank()) revisions[uuid] = item.optInt("revision", 1)
                    }
                }
                // Only mark acknowledged UUIDs as synced. Repeating the same UUID is
                // idempotent on the server and cannot create a second task.
                for (task in pending) {
                    val uuid = task.optString("uuid")
                    revisions[uuid]?.let { store.markSynced(uuid, it) }
                }
            }
            Result.success()
        } catch (_: java.net.SocketTimeoutException) {
            Result.retry()
        } catch (_: java.net.UnknownHostException) {
            Result.retry()
        } catch (_: Exception) {
            Result.retry()
        }
    }
}
