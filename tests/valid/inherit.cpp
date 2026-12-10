#include <iostream>
#include <vector>
#include <map>
#include <string>
#include <algorithm>
using namespace std;

class Shape {
protected:
    string name;
public:
    Shape(const string& n) : name(n) {}
    virtual ~Shape() {}
    virtual double area() const = 0;
    string getName() const { return name; }
};

class Rect : public Shape {
    double w, h;
public:
    Rect(double w, double h) : Shape("rect"), w(w), h(h) {}
    double area() const override { return w * h; }
};

template <typename T>
T add(T a, T b) { return a + b; }

struct Counter {
    int n = 0;
    void inc() { ++n; }
};

namespace util {
    int twice(int x) { return 2 * x; }
}

int main() {
    Rect r(2, 3);
    Shape* s = &r;
    cout << s->getName() << " " << s->area() << endl;
    vector<int> v = {5, 3, 1};
    sort(v.begin(), v.end());
    map<string, int> m;
    m["a"] = 1;
    for (auto& kv : m) cout << kv.first << "=" << kv.second << "\n";
    for (auto it = v.begin(); it != v.end(); ++it) cout << *it << ' ';
    cout << endl << add(2, 3) << " " << add(1.5, 2.5) << " " << util::twice(4) << endl;
    Counter c; c.inc();
    int* p = new int[3];
    p[0] = 1;
    delete[] p;
    string str = "abc";
    str += "def";
    cout << str.size() << " " << (str == "abcdef" ? "eq" : "ne") << endl;
    int a = static_cast<int>(3.9);
    cout << a << endl;
    try { if (a > 2) throw runtime_error("bad"); } catch (const exception& e) { cout << e.what() << endl; }
    return 0;
}
