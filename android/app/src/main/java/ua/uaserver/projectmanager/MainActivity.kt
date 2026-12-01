package ua.uaserver.projectmanager

import android.app.Activity
import android.os.Bundle
import android.view.View
import android.view.inputmethod.EditorInfo
import android.widget.*
import androidx.work.*
import java.util.concurrent.TimeUnit

class MainActivity : Activity() {
    private lateinit var store: TaskStore
    private lateinit var list: LinearLayout
    private lateinit var status: TextView
    private lateinit var site: EditText
    private lateinit var username: EditText
    private lateinit var password: EditText
    private lateinit var connectionPanel: LinearLayout

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        store = TaskStore(this)
        val prefs = SecurePrefs.get(this)
        val root = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setPadding(20,20,20,20) }
        root.addView(TextView(this).apply { text = "UA Project Manager"; textSize = 23f })
        status = TextView(this).apply { text = "Офлайн-режим готовий. Задачі зберігаються на телефоні." }
        root.addView(status)

        val connectionToggle = Button(this).apply { text = "Підключення та синхронізація ▾" }
        root.addView(connectionToggle)
        connectionPanel = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; visibility = View.GONE }
        site = EditText(this).apply { hint = "Адреса сайту (https://...)"; setText(prefs.getString("site", "")) }
        username = EditText(this).apply { hint = "WordPress логін"; setText(prefs.getString("user", "")) }
        password = EditText(this).apply {
            hint = "Пароль застосунку WordPress"
            inputType = 129
            setText(prefs.getString("pass", ""))
        }
        connectionPanel.addView(site); connectionPanel.addView(username); connectionPanel.addView(password)
        connectionPanel.addView(Button(this).apply {
            text = "Зберегти доступ"
            setOnClickListener {
                val url = site.text.toString().trim().trimEnd('/')
                val login = username.text.toString().trim()
                val secret = password.text.toString()
                if (!url.startsWith("https://") || login.isBlank() || secret.isBlank()) {
                    status.text = "Перевірте HTTPS-адресу, логін і пароль застосунку."
                    return@setOnClickListener
                }
                prefs.edit().putString("site", url).putString("user", login).putString("pass", secret).apply()
                connectionPanel.visibility = View.GONE
                connectionToggle.text = "Підключення та синхронізація ▸"
                status.text = "Доступ збережено."
                scheduleSync()
            }
        })
        root.addView(connectionPanel)
        connectionToggle.setOnClickListener {
            connectionPanel.visibility = if (connectionPanel.visibility == View.VISIBLE) View.GONE else View.VISIBLE
            connectionToggle.text = if (connectionPanel.visibility == View.VISIBLE) "Підключення та синхронізація ▾" else "Підключення та синхронізація ▸"
        }

        root.addView(Button(this).apply { text = "Додати задачу"; setOnClickListener { addTask() } })
        root.addView(Button(this).apply {
            text = "Синхронізувати зараз"
            setOnClickListener {
                val work = WorkManager.getInstance(this@MainActivity)
                work.cancelUniqueWork("uapm-task-sync")
                scheduleSync()
                status.text = "Синхронізацію запущено. Якщо мережі немає, вона продовжиться автоматично після її появи."
            }
        })
        val scroll = ScrollView(this)
        list = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        scroll.addView(list); root.addView(scroll, LinearLayout.LayoutParams(-1,0,1f))
        setContentView(root)
        refresh()
        if (site.text.isNotBlank() && username.text.isNotBlank() && password.text.isNotBlank()) scheduleSync()
    }

    private fun configureEnter(edit: EditText) {
        edit.imeOptions = EditorInfo.IME_ACTION_DONE
        edit.setOnEditorActionListener { _, actionId, _ ->
            if (actionId == EditorInfo.IME_ACTION_DONE) {
                val imm = getSystemService(INPUT_METHOD_SERVICE) as android.view.inputmethod.InputMethodManager
                imm.hideSoftInputFromWindow(edit.windowToken, 0)
                edit.clearFocus()
                true
            } else false
        }
    }

    private fun addTask() {
        val title = EditText(this).apply { hint = "Назва задачі"; configureEnter(this) }
        val description = EditText(this).apply { hint = "Опис задачі"; minLines = 3; configureEnter(this) }
        val notes = EditText(this).apply { hint = "Власні нотатки"; minLines = 2; configureEnter(this) }
        val executor = Spinner(this)
        executor.adapter = ArrayAdapter(this, android.R.layout.simple_spinner_dropdown_item,
            listOf("Google AI","ChatGPT","AI Studio","DeepSeek","GitHub Copilot","Власний виконавець"))
        val box = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setPadding(24,12,24,12) }
        box.addView(title); box.addView(description); box.addView(notes); box.addView(executor)
        AlertDialogBuilder.show(this, box, "Нова задача") {
            val t = title.text.toString().trim()
            if (t.isNotEmpty()) {
                store.add(t,description.text.toString(),notes.text.toString(),executor.selectedItem.toString())
                refresh(); scheduleSync()
            }
        }
    }

    private fun editTask(task: LocalTask) {
        val title = EditText(this).apply { hint = "Назва задачі"; setText(task.title); configureEnter(this) }
        val description = EditText(this).apply { hint = "Опис задачі"; minLines = 3; setText(task.description); configureEnter(this) }
        val notes = EditText(this).apply { hint = "Власні нотатки"; minLines = 2; setText(task.notes); configureEnter(this) }
        val executor = EditText(this).apply { hint = "Виконавець"; setText(task.executor); configureEnter(this) }
        val box = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setPadding(24,12,24,12) }
        box.addView(title); box.addView(description); box.addView(notes); box.addView(executor)
        AlertDialogBuilder.show(this, box, "Редагування задачі") {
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
            val row = TextView(this).apply {
                text = task.title
                textSize = 18f
                setPadding(12,18,12,18)
                setOnClickListener { editTask(task) }
            }
            list.addView(row)
            list.addView(TextView(this).apply {
                text = if (task.pending) "Очікує синхронізації" else "Синхронізовано"
                textSize = 12f
                setPadding(12,0,12,10)
            })
            list.addView(View(this).apply { setBackgroundColor(0xFFDDDDDD.toInt()) }, LinearLayout.LayoutParams(-1,1))
        }
    }

    private fun scheduleSync() {
        val request = OneTimeWorkRequestBuilder<SyncWorker>().setConstraints(
            Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()
        ).setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 30, TimeUnit.SECONDS).build()
        WorkManager.getInstance(this).enqueueUniqueWork("uapm-task-sync", ExistingWorkPolicy.REPLACE, request)
        val periodic = PeriodicWorkRequestBuilder<SyncWorker>(15, TimeUnit.MINUTES)
            .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()).build()
        WorkManager.getInstance(this).enqueueUniquePeriodicWork("uapm-task-periodic", ExistingPeriodicWorkPolicy.KEEP, periodic)
    }
}

object AlertDialogBuilder {
    fun show(activity: Activity, view: View, title: String = "Нова задача", onSave: () -> Unit) {
        android.app.AlertDialog.Builder(activity).setTitle(title).setView(view)
            .setNegativeButton("Скасувати", null).setPositiveButton("Зберегти") { _, _ -> onSave() }.show()
    }
}
