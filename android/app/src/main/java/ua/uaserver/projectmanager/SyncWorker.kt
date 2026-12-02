package ua.uaserver.projectmanager

import androidx.work.Worker
import androidx.work.WorkerParameters
import android.content.Context
import java.net.HttpURLConnection
import java.net.URL
import java.util.Base64
import org.json.JSONObject

class SyncWorker(ctx: Context, params: WorkerParameters) : Worker(ctx, params) {
    private fun report(message: String) {
        applicationContext.getSharedPreferences("uapm_sync_state", Context.MODE_PRIVATE)
            .edit().putString("message", message).putLong("updated", System.currentTimeMillis()).apply()
    }

    private fun readResponse(connection: HttpURLConnection): String {
        val code = connection.responseCode
        val stream = if (code in 200..299) connection.inputStream else connection.errorStream
        return stream?.bufferedReader()?.use { it.readText() } ?: ""
    }

    override fun doWork(): Result {
        report("Перевіряю з'єднання із сайтом…")
        val prefs = try { SecurePrefs.get(applicationContext) } catch (_: Exception) { return Result.failure() }
        val site = prefs.getString("site", "")?.trimEnd('/') ?: ""
        val user = prefs.getString("user", "") ?: ""
        val pass = prefs.getString("pass", "") ?: ""
        if (!site.startsWith("https://") || user.isBlank() || pass.isBlank()) { report("Вкажіть HTTPS-адресу сайту, логін і пароль застосунку WordPress."); return Result.failure() }
        val auth = "Basic " + Base64.getEncoder().encodeToString("$user:$pass".toByteArray())
        val store = TaskStore(applicationContext)
        return try {
            report("Підключаюся до WordPress…")
            val get = URL("$site/wp-json/uapm/v1/tasks").openConnection() as HttpURLConnection
            get.requestMethod = "GET"; get.setRequestProperty("Authorization", auth); get.setRequestProperty("Accept", "application/json")
            get.connectTimeout = 12000; get.readTimeout = 20000
            val getCode = get.responseCode
            val response = readResponse(get)
            get.disconnect()
            if (getCode !in 200..299) {
                val detail = try { JSONObject(response).optString("message") } catch (_: Exception) { response.take(180) }
                report("Помилка отримання задач: HTTP $getCode. $detail")
                return if (getCode == 408 || getCode == 429 || getCode >= 500) Result.retry() else Result.failure()
            }
            val serverTasks = JSONObject(response).optJSONArray("tasks")
            if (serverTasks == null) { report("Сервер повернув відповідь без списку задач."); return Result.failure() }
            if (serverTasks != null) for (i in 0 until serverTasks.length()) store.mergeServer(serverTasks.getJSONObject(i))
            for (task in store.pending()) {
                val post = URL("$site/wp-json/uapm/v1/tasks").openConnection() as HttpURLConnection
                post.requestMethod = "POST"; post.doOutput = true; post.setRequestProperty("Authorization", auth)
                post.setRequestProperty("Content-Type", "application/json; charset=utf-8"); post.connectTimeout = 15000; post.readTimeout = 20000
                post.outputStream.use { it.write(task.toString().toByteArray()) }
                val code = post.responseCode
                if (code in 200..299) {
                    val body = readResponse(post)
                    val saved = JSONObject(body).optJSONObject("task")
                    if (saved != null) store.markSynced(task.getString("uuid"), saved.optInt("revision",1))
                } else if (code == 409) {
                    post.disconnect()
                    return Result.retry()
                } else {
                    val errorBody = readResponse(post)
                    val detail = try { JSONObject(errorBody).optString("message") } catch (_: Exception) { errorBody.take(180) }
                    report("Помилка надсилання задачі: HTTP $code. $detail")
                    post.disconnect()
                    return if (code == 408 || code == 429 || code >= 500) Result.retry() else Result.failure()
                }
                post.disconnect()
            }
            report("Синхронізацію завершено. Отримано задач: " + (serverTasks?.length() ?: 0))
            Result.success()
        } catch (e: Exception) {
            report("Помилка з'єднання: " + (e.message ?: e.javaClass.simpleName) + ". Повторю спробу.")
            Result.retry()
        }
    }
}
