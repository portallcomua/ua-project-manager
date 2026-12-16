package ua.uaserver.projectmanager

import android.app.Activity
import androidx.activity.ComponentActivity
import android.os.Bundle
import android.view.View
import android.widget.*
import android.util.Base64
import org.json.JSONArray
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.URL
import androidx.work.*
import java.util.concurrent.TimeUnit

class MainActivity : ComponentActivity() {
    private lateinit var store: TaskStore
    private lateinit var list: LinearLayout
    private lateinit var status: TextView
    private lateinit var site: EditText
    private lateinit var username: EditText
    private lateinit var password: EditText

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        store = TaskStore(this)
        val root = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setPadding(20,20,20,20) }
        root.addView(TextView(this).apply { text = "UA Project Manager · Задачі"; textSize = 23f })
        status = TextView(this).apply { text = "Офлайн-режим готовий. Задачі зберігаються на телефоні." }
        root.addView(status)
        site = EditText(this).apply { hint = "Адреса сайту (https://...)" }
        username = EditText(this).apply { hint = "WordPress логін" }
        password = EditText(this).apply { hint = "Пароль застосунку WordPress"; inputType = 129 }
        val prefs = SecurePrefs.get(this)
        site.setText(prefs.getString("site","")); username.setText(prefs.getString("user","")); password.setText(prefs.getString("pass",""))
        root.addView(site); root.addView(username); root.addView(password)
        root.addView(Button(this).apply { text = "Зберегти доступ і синхронізувати"; setOnClickListener {
            if (!site.text.toString().startsWith("https://")) { status.text = "Потрібна HTTPS-адреса сайту."; return@setOnClickListener }
            prefs.edit().putString("site",site.text.toString()).putString("user",username.text.toString())
                .putString("pass",password.text.toString()).apply()
            scheduleSync(); status.text = "Доступ збережено. Синхронізацію заплановано."; refresh()
        }})
        root.addView(Button(this).apply { text = "Додати задачу"; setOnClickListener { addTask() } })
        root.addView(Button(this).apply { text = "Синхронізувати зараз"; setOnClickListener { status.text = "Запускаю перевірку з'єднання…"; scheduleSync() } })
        root.addView(Button(this).apply { text = "Завдання Cloud Agent · підтвердження"; setOnClickListener { loadCloudAgentTasks() } })
        val scroll = ScrollView(this)
        list = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        scroll.addView(list); root.addView(scroll, LinearLayout.LayoutParams(-1,0,1f))
        setContentView(root)
        refresh()
        status.text = getSharedPreferences("uapm_sync_state", MODE_PRIVATE).getString("message", "Готовий до синхронізації.")
        WorkManager.getInstance(this).getWorkInfosForUniqueWorkLiveData("uapm-task-sync").observe(this) { infos ->
            val state = getSharedPreferences("uapm_sync_state", MODE_PRIVATE)
            status.text = state.getString("message", "Синхронізація…")
            if (infos?.firstOrNull()?.state == WorkInfo.State.SUCCEEDED) refresh()
        }
        scheduleSync()
    }

    private fun addTask() {
        val title = EditText(this).apply { hint = "Назва задачі" }
        val description = EditText(this).apply { hint = "Опис задачі"; minLines = 3 }
        val notes = EditText(this).apply { hint = "Власні нотатки"; minLines = 2 }
        val executor = Spinner(this)
        executor.adapter = ArrayAdapter(this, android.R.layout.simple_spinner_dropdown_item,
            listOf("Google AI","ChatGPT","AI Studio","DeepSeek","GitHub Copilot","Власний виконавець"))
        val box = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setPadding(24,12,24,12) }
        box.addView(title); box.addView(description); box.addView(notes); box.addView(executor)
        AlertDialogBuilder.show(this, box) {
            val t = title.text.toString().trim()
            if (t.isNotEmpty()) { store.add(t,description.text.toString(),notes.text.toString(),executor.selectedItem.toString()); refresh(); scheduleSync() }
        }
    }

    private fun editTask(task: LocalTask) {
        val title = EditText(this).apply { hint = "Назва задачі"; setText(task.title) }
        val description = EditText(this).apply { hint = "Опис задачі"; minLines = 3; setText(task.description) }
        val notes = EditText(this).apply { hint = "Власні нотатки"; minLines = 2; setText(task.notes) }
        val executor = EditText(this).apply { hint = "Виконавець"; setText(task.executor) }
        val box = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setPadding(24,12,24,12) }
        box.addView(title); box.addView(description); box.addView(notes); box.addView(executor)
        AlertDialogBuilder.show(this, box) {
            val t = title.text.toString().trim()
            if (t.isNotEmpty()) {
                store.update(task.uuid,t,description.text.toString(),notes.text.toString(),executor.text.toString())
                refresh(); scheduleSync()
            }
        }
    }

    private fun refresh() {
        list.removeAllViews()
        for (task in store.all()) {
            val card = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setPadding(8,12,8,12) }
            card.addView(TextView(this).apply { text = task.title; textSize = 18f })
            if (task.executor.isNotBlank()) card.addView(TextView(this).apply { text = "Виконавець: " + task.executor })
            if (task.description.isNotBlank()) card.addView(TextView(this).apply { text = task.description })
            if (task.notes.isNotBlank()) card.addView(TextView(this).apply { text = "Нотатки: " + task.notes })
            val done = CheckBox(this).apply { text = "Виконано"; isChecked = task.status == "completed"; setOnCheckedChangeListener { _, checked ->
                store.setStatus(task.uuid, if(checked) "completed" else "pending"); refresh(); scheduleSync()
            }}
            card.addView(done)
            card.addView(Button(this).apply { text = "Редагувати"; setOnClickListener { editTask(task) } })
            card.addView(TextView(this).apply { text = if(task.pending) "Очікує синхронізації" else "Синхронізовано"; textSize = 12f })
            list.addView(card); list.addView(View(this).apply { setBackgroundColor(0xFFDDDDDD.toInt()) }, LinearLayout.LayoutParams(-1,1))
        }
    }


    private fun cloudAgentRequest(path: String, method: String = "GET", body: JSONObject? = null, done: (Int, String) -> Unit) {
        val prefs = SecurePrefs.get(this)
        val base = prefs.getString("site", "")?.trimEnd('/') ?: ""
        val user = prefs.getString("user", "") ?: ""
        val pass = prefs.getString("pass", "") ?: ""
        if (!base.startsWith("https://") || user.isBlank() || pass.isBlank()) {
            status.text = "Спочатку збережи HTTPS-сайт, адміністратора та Application Password."
            return
        }
        Thread {
            var code = 0
            var response = ""
            try {
                val connection = URL("$base/wp-json/uapm-cloud-agent/v1/ai/$path").openConnection() as HttpURLConnection
                connection.requestMethod = method
                connection.connectTimeout = 12000
                connection.readTimeout = 20000
                connection.setRequestProperty("Authorization", "Basic " + Base64.encodeToString("$user:$pass".toByteArray(), Base64.NO_WRAP))
                connection.setRequestProperty("Accept", "application/json")
                if (body != null) {
                    connection.doOutput = true
                    connection.setRequestProperty("Content-Type", "application/json; charset=utf-8")
                    connection.outputStream.use { it.write(body.toString().toByteArray(Charsets.UTF_8)) }
                }
                code = connection.responseCode
                val stream = if (code in 200..299) connection.inputStream else connection.errorStream
                response = stream?.bufferedReader()?.use { it.readText() } ?: ""
                connection.disconnect()
            } catch (e: Exception) { response = e.message ?: "Помилка з'єднання" }
            runOnUiThread { done(code, response) }
        }.start()
    }

    private fun loadCloudAgentTasks() {
        status.text = "Завантажую завдання Cloud Agent…"
        list.removeAllViews()
        cloudAgentRequest("tasks?limit=40") { code, response ->
            if (code !in 200..299) {
                status.text = "Не вдалося завантажити завдання Cloud Agent (HTTP $code): $response"
                return@cloudAgentRequest
            }
            try {
                val tasks = JSONArray(response)
                status.text = "Завдань Cloud Agent: ${tasks.length()}"
                for (i in 0 until tasks.length()) {
                    val task = tasks.getJSONObject(i)
                    val id = task.optInt("id")
                    val state = task.optString("status", "pending")
                    val card = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setPadding(10,14,10,14) }
                    card.addView(TextView(this).apply { text = "Завдання #$id — $state"; textSize = 18f })
                    card.addView(TextView(this).apply { text = "Сайт: ${task.optString("site_id")} · ${task.optString("provider")} / ${task.optString("model")} · токени: ${task.optInt("total_tokens")}" })
                    card.addView(TextView(this).apply { text = task.optString("prompt"); setPadding(0,8,0,8) })
                    val pending = task.optJSONObject("pending_approval")
                    if (state == "awaiting_approval" && pending != null) {
                        card.addView(TextView(this).apply { text = "Очікує дозволу: ${pending.optString("action")} · ${pending.optString("site")}"; setPadding(0,4,0,8) })
                        val controls = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
                        controls.addView(Button(this@MainActivity).apply {
                            text = "Підтвердити"
                            setOnClickListener {
                                isEnabled = false
                                cloudAgentRequest("tasks/$id/approve", "POST", JSONObject()) { resultCode, result ->
                                    status.text = if (resultCode in 200..299) "Завдання #$id підтверджено. Агент продовжує роботу." else "Не вдалося підтвердити #$id: $result"
                                    loadCloudAgentTasks()
                                }
                            }
                        })
                        controls.addView(Button(this@MainActivity).apply {
                            text = "Відхилити"
                            setOnClickListener {
                                isEnabled = false
                                cloudAgentRequest("tasks/$id/reject", "POST", JSONObject()) { resultCode, result ->
                                    status.text = if (resultCode in 200..299) "Завдання #$id відхилено." else "Не вдалося відхилити #$id: $result"
                                    loadCloudAgentTasks()
                                }
                            }
                        })
                        card.addView(controls)
                    }
                    list.addView(card)
                    list.addView(View(this).apply { setBackgroundColor(0xFFDDDDDD.toInt()) }, LinearLayout.LayoutParams(-1,1))
                }
            } catch (e: Exception) { status.text = "Помилка читання завдань Cloud Agent: ${e.message}" }
        }
    }

    private fun scheduleSync() {
        val request = OneTimeWorkRequestBuilder<SyncWorker>()
            .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 30, TimeUnit.SECONDS).build()
        // Replace stale queued/retrying work; the worker itself reports real network errors.
        WorkManager.getInstance(this).enqueueUniqueWork("uapm-task-sync", ExistingWorkPolicy.REPLACE, request)
        val periodic = PeriodicWorkRequestBuilder<SyncWorker>(15, TimeUnit.MINUTES).build()
        WorkManager.getInstance(this).enqueueUniquePeriodicWork("uapm-task-periodic", ExistingPeriodicWorkPolicy.KEEP, periodic)
    }
}

object AlertDialogBuilder {
    fun show(activity: Activity, view: View, onSave: () -> Unit) {
        android.app.AlertDialog.Builder(activity).setTitle("Нова задача").setView(view)
            .setNegativeButton("Скасувати", null).setPositiveButton("Зберегти") { _, _ -> onSave() }.show()
    }
}
